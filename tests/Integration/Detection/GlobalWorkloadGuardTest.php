<?php

declare(strict_types=1);

namespace Tests\Integration\Detection;

use App\Api\WorkloadGuard;
use App\Core\Response;
use App\Modules\Http\HttpClientInterface;
use App\Modules\Http\HttpResponse;
use LogicException;
use PHPUnit\Framework\Attributes\BackupGlobals;
use PHPUnit\Framework\TestCase;
use Tests\Support\ApiFakeHttpClient;
use Tests\Support\ApiTestKernel;

/**
 * Integration coverage for the host-global detection workload guard.
 *
 * Exercises the real web and API routes through a production-shaped kernel to
 * prove that both expensive detection entry points share one capacity pool,
 * release slots on every exit path, reject predictably at capacity, and do not
 * bypass authentication or rate limiting.
 *
 * Design philosophy:
 *
 * - Real assembly: routes, container bindings, controllers, and the guard are
 *   wired exactly as in production.
 * - Offline and deterministic: HTTP transport is faked and no test relies on
 *   timing, sleeping, or process forking.
 */
#[BackupGlobals(true)]
final class GlobalWorkloadGuardTest extends TestCase
{
    private ?ApiTestKernel $kernel = null;

    protected function tearDown(): void
    {
        if ($this->kernel !== null) {
            $this->kernel->cleanup();
            $this->kernel = null;
        }
    }

    public function test_successful_web_detection_acquires_and_releases_the_shared_slot(): void
    {
        $this->kernel = ApiTestKernel::create(maxConcurrent: 1);

        self::assertSame(200, $this->web('example.com')->status());
        self::assertSame(200, $this->web('other.example.com')->status());

        $guard = $this->guard();
        self::assertTrue($guard->acquire());
        $guard->release();
    }

    public function test_successful_api_detection_acquires_and_releases_the_shared_slot(): void
    {
        $this->kernel = ApiTestKernel::create(maxConcurrent: 1);

        self::assertSame(200, $this->api('example.com')->status());
        self::assertSame(200, $this->api('other.example.com')->status());

        $guard = $this->guard();
        self::assertTrue($guard->acquire());
        $guard->release();
    }

    public function test_web_detection_is_rejected_when_capacity_is_exhausted(): void
    {
        $this->kernel = ApiTestKernel::create(maxConcurrent: 1);

        $guard = $this->guard();
        self::assertTrue($guard->acquire());

        try {
            $response = $this->web();
        } finally {
            $guard->release();
        }

        self::assertSame(429, $response->status());
        self::assertStringContainsString('The server is busy. Try again later.', $response->content());
        self::assertStringNotContainsString('WordPress', $response->content());

        $client = $this->kernel->container->get(HttpClientInterface::class);
        self::assertInstanceOf(ApiFakeHttpClient::class, $client);
        self::assertSame([], $client->requestedUrls());
    }

    public function test_api_detection_is_rejected_when_capacity_is_exhausted(): void
    {
        $this->kernel = ApiTestKernel::create(maxConcurrent: 1);

        $guard = $this->guard();
        self::assertTrue($guard->acquire());

        try {
            $response = $this->api();
        } finally {
            $guard->release();
        }

        self::assertSame(429, $response->status());

        self::assertFalse($this->successFlag($response));
        self::assertSame('rate_limited', $this->errorCode($response));
        self::assertSame('The server is busy. Try again later.', $this->errorMessage($response));
    }

    public function test_web_and_api_share_one_slot_pool(): void
    {
        $this->kernel = ApiTestKernel::create(maxConcurrent: 1);

        $guard = $this->guard();
        self::assertTrue($guard->acquire());

        try {
            $web = $this->web();
            $api = $this->api();
        } finally {
            $guard->release();
        }

        self::assertSame(429, $web->status());
        self::assertSame(429, $api->status());
        self::assertSame(200, $this->web('web-after-release.example.com')->status());
        self::assertSame(200, $this->api('api-after-release.example.com')->status());
    }

    public function test_slot_is_released_after_an_api_cache_hit_early_return(): void
    {
        $this->kernel = ApiTestKernel::create(maxConcurrent: 1);

        self::assertSame(200, $this->api('cached.example.com')->status());

        $client = $this->kernel->container->get(HttpClientInterface::class);
        self::assertInstanceOf(ApiFakeHttpClient::class, $client);
        self::assertCount(2, $client->requestedUrls());

        // The second request returns from the cache inside the guarded try
        // block. The third request proves that early return released the slot.
        self::assertSame(200, $this->api('cached.example.com')->status());
        self::assertCount(2, $client->requestedUrls());
        self::assertSame(200, $this->api('third.example.com')->status());
    }

    public function test_slot_is_released_when_detection_throws(): void
    {
        $client = new ThrowingOnceHttpClient(
            new ApiFakeHttpClient(ApiTestKernel::HOMEPAGE_HTML, ApiTestKernel::STYLESHEET_CSS),
        );
        $this->kernel = ApiTestKernel::create(maxConcurrent: 1, client: $client);

        self::assertSame(500, $this->web('crash.example.com')->status());
        self::assertSame(200, $this->web('recovered.example.com')->status());
    }

    public function test_authentication_is_enforced_before_the_guard_is_consulted(): void
    {
        $this->kernel = ApiTestKernel::create(apiKeys: ['valid-secret-key'], maxConcurrent: 1);

        $guard = $this->guard();
        self::assertTrue($guard->acquire());

        try {
            $unauthorized = $this->api('example.com', ['HTTP_AUTHORIZATION' => 'Bearer wrong-key']);
            $csrfRejected = $this->kernel->handleRequest(
                'POST',
                '/detect',
                ['url' => 'example.com'],
                [],
                false,
            );
        } finally {
            $guard->release();
        }

        self::assertSame(401, $unauthorized->status());
        self::assertSame(403, $csrfRejected->status());
    }

    public function test_rate_limiting_is_enforced_before_the_guard_is_consulted(): void
    {
        $this->kernel = ApiTestKernel::create(anonymousLimit: 1, maxConcurrent: 1);

        self::assertSame(200, $this->api('first.example.com')->status());

        $guard = $this->guard();
        self::assertTrue($guard->acquire());

        try {
            $response = $this->api('second.example.com');
        } finally {
            $guard->release();
        }

        self::assertSame(429, $response->status());

        self::assertSame('rate_limited', $this->errorCode($response));
        self::assertSame('Rate limit exceeded. Try again later.', $this->errorMessage($response));
        self::assertArrayHasKey('Retry-After', $response->headers());
    }

    public function test_guard_storage_failure_fails_closed_for_web_and_api(): void
    {
        $storageFile = sys_get_temp_dir() . '/workload-guard-file-' . uniqid('', true);
        file_put_contents($storageFile, 'not-a-directory');

        try {
            $guard = new WorkloadGuard($storageFile, 1);
            $this->kernel = ApiTestKernel::create(workloadGuard: $guard);

            $web = $this->web();
            $api = $this->api();

            self::assertSame(429, $web->status());
            self::assertStringContainsString('The server is busy. Try again later.', $web->content());
            self::assertSame(429, $api->status());
            self::assertSame('rate_limited', $this->errorCode($api));
        } finally {
            @unlink($storageFile);
        }
    }

    private function web(string $url = 'example.com'): Response
    {
        self::assertNotNull($this->kernel);

        return $this->kernel->handleRequest(
            'POST',
            '/detect',
            ['url' => $url],
            ['REMOTE_ADDR' => '198.51.100.7'],
        );
    }

    /**
     * @param array<string, mixed> $server Additional server variables.
     */
    private function api(string $url = 'example.com', array $server = []): Response
    {
        self::assertNotNull($this->kernel);

        $body = json_encode(['url' => $url], JSON_THROW_ON_ERROR);

        return $this->kernel->handle($body, array_merge([
            'HTTP_CONTENT_TYPE' => 'application/json',
            'REMOTE_ADDR' => '198.51.100.7',
        ], $server));
    }

    private function guard(): WorkloadGuard
    {
        self::assertNotNull($this->kernel);

        $guard = $this->kernel->container->get(WorkloadGuard::class);
        self::assertInstanceOf(WorkloadGuard::class, $guard);

        return $guard;
    }

    /**
     * @return array<mixed>
     */
    private function payload(Response $response): array
    {
        $payload = json_decode($response->content(), true);
        self::assertIsArray($payload);

        return $payload;
    }

    private function successFlag(Response $response): bool
    {
        $success = $this->payload($response)['success'] ?? null;
        self::assertIsBool($success);

        return $success;
    }

    private function errorCode(Response $response): string
    {
        $error = $this->firstError($response);
        $code = $error['code'] ?? null;
        self::assertIsString($code);

        return $code;
    }

    private function errorMessage(Response $response): string
    {
        $error = $this->firstError($response);
        $message = $error['message'] ?? null;
        self::assertIsString($message);

        return $message;
    }

    /**
     * @return array<mixed>
     */
    private function firstError(Response $response): array
    {
        $errors = $this->payload($response)['errors'] ?? null;
        self::assertIsArray($errors);

        $first = $errors[0] ?? null;
        self::assertIsArray($first);

        return $first;
    }
}

/**
 * HTTP client that fails exactly once so a request exits through the guard's
 * exception path, then delegates to the normal offline fixture client.
 */
final class ThrowingOnceHttpClient implements HttpClientInterface
{
    private int $calls = 0;

    public function __construct(private readonly HttpClientInterface $delegate)
    {
    }

    public function get(string $url): HttpResponse
    {
        if ($this->calls++ === 0) {
            throw new LogicException('simulated detection crash');
        }

        return $this->delegate->get($url);
    }
}
