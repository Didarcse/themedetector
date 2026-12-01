<?php

declare(strict_types=1);

namespace Tests\Integration\Api;

use App\Api\RateLimiter;
use App\Core\Response;
use App\Logging\LogLevel;
use App\Logging\SecurityEventLogger;
use PHPUnit\Framework\Attributes\BackupGlobals;
use PHPUnit\Framework\TestCase;
use Tests\Support\ApiTestKernel;

/**
 * End-to-end tests for TD-API-01 auth-rejection logging throttling.
 *
 * The logging limiter is deliberately independent from the API request
 * limiters: it suppresses event emission only, never authentication. Every
 * rejection reason shares one per-REMOTE_ADDR budget so switching reasons or
 * forwarding headers cannot reset it.
 */
#[BackupGlobals(true)]
final class ApiAuthRejectionLoggingLimitTest extends TestCase
{
    private const NOW = 1_700_000_000;

    private ?ApiTestKernel $kernel = null;

    protected function tearDown(): void
    {
        if ($this->kernel !== null) {
            $this->kernel->cleanup();
            $this->kernel = null;
        }
    }

    public function test_repeated_missing_key_attempts_from_one_ip_share_one_log_event(): void
    {
        $this->kernel = ApiTestKernel::create(
            apiKeys: ['valid-key'],
            authLogLimit: 1,
            authLogWindowSeconds: 3600,
            now: self::NOW,
        );

        $server = ['REMOTE_ADDR' => '203.0.113.10'];

        for ($attempt = 0; $attempt < 3; $attempt++) {
            $response = $this->post('{"url":"example.com"}', $server);

            self::assertSame(401, $response->status());
            self::assertSame('unauthorized', $this->errorCode($this->payload($response)));
        }

        $records = $this->authRecords();

        self::assertCount(1, $records);
        self::assertSame('missing_api_key', $records[0]['context']['reason']);
        self::assertFalse($records[0]['context']['has_authorization']);
    }

    public function test_repeated_invalid_key_attempts_from_one_ip_share_one_log_event(): void
    {
        $this->kernel = ApiTestKernel::create(
            apiKeys: ['valid-key'],
            authLogLimit: 1,
            authLogWindowSeconds: 3600,
            now: self::NOW,
        );

        $server = ['REMOTE_ADDR' => '203.0.113.11'];

        foreach (['wrong-one', 'wrong-two', 'wrong-three'] as $wrongKey) {
            $response = $this->post(
                '{"url":"example.com"}',
                $server + ['HTTP_AUTHORIZATION' => 'Bearer ' . $wrongKey],
            );

            self::assertSame(401, $response->status());
        }

        $records = $this->authRecords();

        self::assertCount(1, $records);
        self::assertSame('invalid_api_key', $records[0]['context']['reason']);
        self::assertTrue($records[0]['context']['has_authorization']);

        $encoded = json_encode($records, JSON_THROW_ON_ERROR);

        self::assertStringNotContainsString('wrong-one', $encoded);
        self::assertStringNotContainsString('wrong-two', $encoded);
        self::assertStringNotContainsString('wrong-three', $encoded);
        self::assertStringNotContainsString('valid-key', $encoded);
        self::assertStringNotContainsString('Bearer', $encoded);
    }

    public function test_invalid_authorization_scheme_is_limited_and_returns_401(): void
    {
        $this->kernel = ApiTestKernel::create(
            apiKeys: ['valid-key'],
            authLogLimit: 1,
            authLogWindowSeconds: 3600,
            now: self::NOW,
        );

        $server = ['REMOTE_ADDR' => '203.0.113.12'];

        foreach (['Basic abcdef', 'Bearer', 'Token abcdef'] as $header) {
            $response = $this->post(
                '{"url":"example.com"}',
                $server + ['HTTP_AUTHORIZATION' => $header],
            );

            self::assertSame(401, $response->status());
        }

        $records = $this->authRecords();

        self::assertCount(1, $records);
        self::assertSame('invalid_authorization_scheme', $records[0]['context']['reason']);
        self::assertTrue($records[0]['context']['has_authorization']);
    }

    public function test_changing_rejection_reason_cannot_bypass_the_per_ip_budget(): void
    {
        $this->kernel = ApiTestKernel::create(
            apiKeys: ['valid-key'],
            authLogLimit: 1,
            authLogWindowSeconds: 3600,
            now: self::NOW,
        );

        $server = ['REMOTE_ADDR' => '203.0.113.13'];

        $responses = [
            $this->post('{"url":"example.com"}', $server),
            $this->post('{"url":"example.com"}', $server + ['HTTP_AUTHORIZATION' => 'Basic abcdef']),
            $this->post('{"url":"example.com"}', $server + ['HTTP_AUTHORIZATION' => 'Bearer wrong-key']),
        ];

        foreach ($responses as $response) {
            self::assertSame(401, $response->status());
        }

        $records = $this->authRecords();

        self::assertCount(1, $records);
        self::assertSame('missing_api_key', $records[0]['context']['reason']);
    }

    public function test_different_ips_have_independent_log_budgets(): void
    {
        $this->kernel = ApiTestKernel::create(
            apiKeys: ['valid-key'],
            authLogLimit: 1,
            authLogWindowSeconds: 3600,
            now: self::NOW,
        );

        $first = ['REMOTE_ADDR' => '203.0.113.20'];
        $second = ['REMOTE_ADDR' => '198.51.100.20'];

        self::assertSame(401, $this->post('{"url":"example.com"}', $first)->status());
        self::assertSame(401, $this->post('{"url":"example.com"}', $first)->status());
        self::assertSame(401, $this->post('{"url":"example.com"}', $second)->status());

        $records = $this->authRecords();

        self::assertCount(2, $records);
        self::assertSame('missing_api_key', $records[0]['context']['reason']);
        self::assertSame('missing_api_key', $records[1]['context']['reason']);
    }

    public function test_requests_still_receive_401_after_the_log_budget_is_exhausted(): void
    {
        $this->kernel = ApiTestKernel::create(
            apiKeys: ['valid-key'],
            authLogLimit: 1,
            authLogWindowSeconds: 3600,
            now: self::NOW,
        );

        $server = ['REMOTE_ADDR' => '203.0.113.30'];

        self::assertSame(401, $this->post('{"url":"example.com"}', $server)->status());

        $exhausted = $this->post('{"url":"example.com"}', $server);

        self::assertSame(401, $exhausted->status());
        self::assertSame('unauthorized', $this->errorCode($this->payload($exhausted)));
        self::assertArrayNotHasKey('Retry-After', $exhausted->headers());
        self::assertArrayNotHasKey('X-RateLimit-Limit', $exhausted->headers());
        self::assertCount(1, $this->authRecords());
    }

    public function test_valid_authentication_is_unaffected_by_the_log_budget(): void
    {
        $this->kernel = ApiTestKernel::create(
            apiKeys: ['valid-key'],
            authLogLimit: 1,
            authLogWindowSeconds: 3600,
            now: self::NOW,
        );

        $server = ['REMOTE_ADDR' => '203.0.113.31'];

        $rejected = $this->post(
            '{"url":"example.com"}',
            $server + ['HTTP_AUTHORIZATION' => 'Bearer wrong-key'],
        );
        self::assertSame(401, $rejected->status());

        $authenticated = $this->post(
            '{"url":"example.com"}',
            $server + ['HTTP_AUTHORIZATION' => 'Bearer valid-key'],
        );
        self::assertSame(200, $authenticated->status());
        self::assertTrue($this->payload($authenticated)['success']);

        $again = $this->post(
            '{"url":"example.com"}',
            $server + ['HTTP_AUTHORIZATION' => 'Bearer valid-key'],
        );
        self::assertSame(200, $again->status());

        $records = $this->authRecords();

        self::assertCount(1, $records);
        self::assertSame('invalid_api_key', $records[0]['context']['reason']);
    }

    public function test_limiter_storage_failure_does_not_break_authentication_responses(): void
    {
        $blocker = tempnam(sys_get_temp_dir(), 'td-auth-log-');
        self::assertIsString($blocker);

        try {
            $failingLimiter = new RateLimiter(
                $blocker,
                1,
                60,
                'api-auth-log',
                static fn (): int => self::NOW,
            );

            $this->kernel = ApiTestKernel::create(
                apiKeys: ['valid-key'],
                authLogLimiter: $failingLimiter,
                now: self::NOW,
            );

            $server = ['REMOTE_ADDR' => '203.0.113.40'];

            $missing = $this->post('{"url":"example.com"}', $server);
            $invalid = $this->post(
                '{"url":"example.com"}',
                $server + ['HTTP_AUTHORIZATION' => 'Bearer wrong-key'],
            );

            self::assertSame(401, $missing->status());
            self::assertSame('unauthorized', $this->errorCode($this->payload($missing)));
            self::assertSame(401, $invalid->status());
            self::assertSame('unauthorized', $this->errorCode($this->payload($invalid)));

            $records = $this->authRecords();

            self::assertCount(2, $records);
            self::assertSame('missing_api_key', $records[0]['context']['reason']);
            self::assertSame('invalid_api_key', $records[1]['context']['reason']);
        } finally {
            @unlink($blocker);
        }
    }

    public function test_forwarded_headers_cannot_spoof_the_logging_identity(): void
    {
        $this->kernel = ApiTestKernel::create(
            apiKeys: ['valid-key'],
            authLogLimit: 1,
            authLogWindowSeconds: 3600,
            now: self::NOW,
        );

        $firstIp = ['REMOTE_ADDR' => '203.0.113.50'];
        $secondIp = ['REMOTE_ADDR' => '198.51.100.50'];

        self::assertSame(401, $this->post('{"url":"example.com"}', $firstIp)->status());

        $spoofedSameIp = $this->post(
            '{"url":"example.com"}',
            $firstIp + ['HTTP_X_FORWARDED_FOR' => '192.0.2.99'],
        );
        self::assertSame(401, $spoofedSameIp->status());

        $spoofedOtherIp = $this->post(
            '{"url":"example.com"}',
            $secondIp + ['HTTP_X_FORWARDED_FOR' => '203.0.113.50'],
        );
        self::assertSame(401, $spoofedOtherIp->status());

        self::assertCount(2, $this->authRecords());
    }

    public function test_normal_api_rate_limiting_remains_independent(): void
    {
        $this->kernel = ApiTestKernel::create(
            anonymousLimit: 1,
            windowSeconds: 3600,
            authLogLimit: 1,
            authLogWindowSeconds: 3600,
            now: self::NOW,
        );

        $server = ['REMOTE_ADDR' => '203.0.113.60'];

        self::assertSame(
            401,
            $this->post(
                '{"url":"example.com"}',
                $server + ['HTTP_AUTHORIZATION' => 'Basic abcdef'],
            )->status(),
        );
        self::assertSame(
            401,
            $this->post(
                '{"url":"example.com"}',
                $server + ['HTTP_AUTHORIZATION' => 'Basic abcdef'],
            )->status(),
        );

        $allowed = $this->post('{"url":"example.com"}', $server);
        self::assertSame(200, $allowed->status());
        self::assertSame('1', $allowed->headers()['X-RateLimit-Limit'] ?? null);

        $rateLimited = $this->post('{"url":"example.com"}', $server);
        self::assertSame(429, $rateLimited->status());
        self::assertArrayHasKey('Retry-After', $rateLimited->headers());
        self::assertSame('rate_limited', $this->errorCode($this->payload($rateLimited)));

        self::assertCount(1, $this->authRecords());
        self::assertCount(1, $this->kernel->logger->recordsFor(SecurityEventLogger::API_RATE_LIMIT_DENIED));
    }

    /**
     * @param array<string, mixed> $server Additional server overrides.
     */
    private function post(string $body, array $server = []): Response
    {
        self::assertNotNull($this->kernel);

        return $this->kernel->handle(
            $body,
            array_merge(['HTTP_CONTENT_TYPE' => 'application/json'], $server),
        );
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

    /**
     * @param array<mixed> $payload The decoded API envelope.
     */
    private function errorCode(array $payload): string
    {
        $errors = $payload['errors'];
        self::assertIsArray($errors);

        $error = $errors[0];
        self::assertIsArray($error);

        $code = $error['code'];
        self::assertIsString($code);

        return $code;
    }

    /**
     * @return list<array{level: LogLevel, event: string, context: array<string, mixed>}>
     */
    private function authRecords(): array
    {
        self::assertNotNull($this->kernel);

        return $this->kernel->logger->recordsFor(SecurityEventLogger::API_AUTH_REJECTED);
    }
}
