<?php

declare(strict_types=1);

namespace Tests\Integration\Http;

use App\Modules\Http\Curl\NativeCurlAdapter;
use App\Modules\Http\CurlFactory;
use App\Modules\Http\CurlHttpClient;
use App\Modules\Http\Exceptions\HttpClientException;
use App\Modules\Http\HttpException;
use App\Modules\Http\ResolvedDestination;
use App\Modules\Http\UrlHostPolicy;
use PHPUnit\Framework\TestCase;
use Tests\Support\LoopbackCurlAdapter;
use Tests\Support\LoopbackDestinationFactory;
use Tests\Support\RecordingLoopbackCurlAdapter;

/**
 * Integration tests for TD-SSRF-01 DNS pinning.
 *
 * The hosts used here are .invalid names that the system resolver cannot
 * answer. LoopbackDestinationFactory pins them to the local fixture server,
 * and LoopbackCurlAdapter mirrors the production pinning path with a
 * test-only loopback validator. If the transport re-resolved the hostname,
 * every request in this class would fail before reaching the fixture.
 *
 * The production transports are tested separately with the same test-created
 * destinations and must reject them before any network activity. Legacy
 * HttpClient redirect re-resolution is covered at unit level because its
 * production transport cannot be pointed at a loopback fixture without
 * relaxing validation.
 */
final class DnsPinningTest extends TestCase
{
    private const ROUTER = __DIR__ . '/../../Fixtures/Http/dns-pinning-router.php';

    private int $port;

    /** @var resource|false|null */
    private $process;

    /** @var resource[] */
    private array $pipes = [];

    private string $hitLog;

    protected function setUp(): void
    {
        $this->port = $this->freePort();
        $this->hitLog = sys_get_temp_dir() . '/dnspin-hit-' . uniqid('', true) . '.log';
        $this->startServer();

        try {
            $this->waitUntilReady();
        } catch (\Throwable $exception) {
            $this->tearDown();

            throw $exception;
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->pipes as $pipe) {
            if (is_resource($pipe)) {
                fclose($pipe);
            }
        }

        if (isset($this->process) && is_resource($this->process)) {
            $process = $this->process;
            $this->terminateServer();
            proc_close($process);
        }

        if (PHP_OS_FAMILY === 'Windows' && $this->isPortListening()) {
            $listener = $this->listenerPidOnPort();

            if ($listener > 0) {
                exec('taskkill /F /T /PID ' . $listener . ' 2>NUL');
                $this->waitForPortRelease();
            }
        }

        @unlink($this->hitLog);
    }

    public function test_pinned_ipv4_address_is_used_without_a_second_dns_lookup(): void
    {
        $calls = 0;
        $url = "http://first-pinned.invalid:{$this->port}/host";
        $destination = $this->loopbackDestination($url, $calls);

        $response = $this->testAdapter()->execute($url, 10, 'Test/1.0', $destination);

        self::assertSame(200, $response->statusCode());
        self::assertSame("first-pinned.invalid:{$this->port}", $response->body());
        self::assertStringContainsString('/host', $this->hitLogContents());
        self::assertSame(1, $calls, 'The pin must be created from exactly one test resolution.');
    }

    public function test_uppercase_hostname_still_uses_the_pinned_address_without_a_second_dns_lookup(): void
    {
        $calls = 0;
        $url = "http://FIRST-PINNED.INVALID:{$this->port}/host";
        $destination = $this->loopbackDestination($url, $calls);

        $response = $this->testAdapter()->execute($url, 10, 'Test/1.0', $destination);

        self::assertSame(200, $response->statusCode());
        self::assertSame("FIRST-PINNED.INVALID:{$this->port}", $response->body());
        self::assertSame(1, $calls);
    }

    public function test_every_redirect_hop_uses_a_fresh_pinned_destination(): void
    {
        $calls = 0;
        $url = "http://first-pinned.invalid:{$this->port}/redirect-pinned";

        $firstResponse = $this->testAdapter()->execute(
            $url,
            10,
            'Test/1.0',
            $this->loopbackDestination($url, $calls),
        );

        self::assertSame(302, $firstResponse->statusCode());

        $redirectUrl = $this->location($firstResponse->rawHeaders());
        self::assertSame("http://second-pinned.invalid:{$this->port}/host", $redirectUrl);

        $secondResponse = $this->testAdapter()->execute(
            $redirectUrl,
            10,
            'Test/1.0',
            $this->loopbackDestination($redirectUrl, $calls),
        );

        self::assertSame(200, $secondResponse->statusCode());
        self::assertSame("second-pinned.invalid:{$this->port}", $secondResponse->body());
        self::assertStringContainsString('/redirect-pinned', $this->hitLogContents());
        self::assertStringContainsString('/host', $this->hitLogContents());
        self::assertSame(2, $calls, 'Each redirect hostname must be pinned exactly once.');
    }

    public function test_curl_client_same_hostname_redirect_uses_two_distinct_pins(): void
    {
        $resolutions = [];
        $policy = new UrlHostPolicy(static function (string $host) use (&$resolutions): array {
            $resolutions[] = $host;

            return count($resolutions) === 1 ? ['93.184.216.34'] : ['8.8.8.8'];
        });

        $adapter = new RecordingLoopbackCurlAdapter();
        $client = new CurlHttpClient($adapter, 10, 'Test/1.0', $policy);
        $initialUrl = "http://same-pinned.invalid:{$this->port}/redirect-same-host";
        $finalUrl = "http://same-pinned.invalid:{$this->port}/host";

        $response = $client->get($initialUrl);

        self::assertSame(200, $response->statusCode());
        self::assertSame($initialUrl, $response->originalUrl());
        self::assertSame($finalUrl, $response->finalUrl());
        self::assertSame("same-pinned.invalid:{$this->port}", $response->body());
        self::assertSame([$initialUrl, $finalUrl], $adapter->urls());
        self::assertSame(
            ['same-pinned.invalid', 'same-pinned.invalid'],
            $resolutions,
            'The redirect must re-resolve the same hostname instead of reusing the first answer.',
        );

        $destinations = $adapter->destinations();
        self::assertCount(2, $destinations);
        self::assertNotSame($destinations[0], $destinations[1]);
        self::assertSame('same-pinned.invalid', $destinations[0]->host());
        self::assertSame('same-pinned.invalid', $destinations[1]->host());
        self::assertSame(['93.184.216.34'], $destinations[0]->addresses());
        self::assertSame(['8.8.8.8'], $destinations[1]->addresses());

        $resolveEntries = $adapter->resolveEntries();
        self::assertSame([
            ["same-pinned.invalid:{$this->port}:93.184.216.34"],
            ["same-pinned.invalid:{$this->port}:8.8.8.8"],
        ], $resolveEntries, 'Each hop must carry its own CURLOPT_RESOLVE pin.');
        self::assertNotSame($resolveEntries[0], $resolveEntries[1]);

        $hits = $this->hitLogContents();
        self::assertStringContainsString('/redirect-same-host', $hits);
        self::assertStringContainsString('/host', $hits);
    }

    public function test_unsafe_redirect_target_is_rejected_before_a_second_request(): void
    {
        $calls = 0;
        $url = "http://first-pinned.invalid:{$this->port}/redirect-unsafe";

        $response = $this->testAdapter()->execute(
            $url,
            10,
            'Test/1.0',
            $this->loopbackDestination($url, $calls),
        );

        self::assertSame(302, $response->statusCode());

        $redirectUrl = $this->location($response->rawHeaders());
        self::assertSame("http://unsafe-pinned.invalid:{$this->port}/secret", $redirectUrl);

        $policy = new UrlHostPolicy(static fn (string $host): array => ['10.0.0.5']);

        try {
            $policy->resolveDestination($redirectUrl);
            self::fail('An unsafe redirect target must be rejected by the production policy.');
        } catch (HttpClientException $exception) {
            self::assertSame('Invalid URL.', $exception->getMessage());
        }

        $hits = $this->hitLogContents();
        self::assertStringContainsString('/redirect-unsafe', $hits);
        self::assertStringNotContainsString('/secret', $hits);
        self::assertSame(1, $calls);
    }

    public function test_production_adapter_rejects_test_created_ipv4_loopback(): void
    {
        $url = "http://127.0.0.1:{$this->port}/host";
        $destination = LoopbackDestinationFactory::create('127.0.0.1', $this->port, ['127.0.0.1'], true);

        try {
            (new NativeCurlAdapter())->execute($url, 5, 'Test/1.0', $destination);
            self::fail('The production adapter must reject a loopback destination.');
        } catch (HttpClientException $exception) {
            self::assertSame('Destination address is not permitted.', $exception->getMessage());
        }

        self::assertSame('', $this->hitLogContents(), 'No request may reach the fixture server.');
    }

    public function test_production_adapter_rejects_test_created_ipv6_loopback(): void
    {
        $url = "http://[::1]:{$this->port}/host";
        $destination = LoopbackDestinationFactory::create('::1', $this->port, ['::1'], true);

        try {
            (new NativeCurlAdapter())->execute($url, 5, 'Test/1.0', $destination);
            self::fail('The production adapter must reject an IPv6 loopback destination.');
        } catch (HttpClientException $exception) {
            self::assertSame('Destination address is not permitted.', $exception->getMessage());
        }

        self::assertSame('', $this->hitLogContents(), 'No request may reach the fixture server.');
    }

    public function test_production_factory_rejects_test_created_loopback(): void
    {
        $destination = LoopbackDestinationFactory::create('127.0.0.1', $this->port, ['127.0.0.1'], true);

        try {
            CurlFactory::create($destination);
            self::fail('The production cURL factory must reject a loopback destination.');
        } catch (HttpException $exception) {
            self::assertSame('Destination address is not permitted.', $exception->getMessage());
        }

        self::assertSame('', $this->hitLogContents(), 'Handle creation must not perform network activity.');
    }

    private function testAdapter(): LoopbackCurlAdapter
    {
        return new LoopbackCurlAdapter();
    }

    private function loopbackDestination(string $url, int &$calls): ResolvedDestination
    {
        return LoopbackDestinationFactory::forUrl(
            $url,
            static function (string $host) use (&$calls): array {
                $calls++;

                return match ($host) {
                    'first-pinned.invalid', 'second-pinned.invalid' => ['127.0.0.1'],
                    default => [],
                };
            },
        );
    }

    private function location(string $rawHeaders): string
    {
        $matches = [];

        self::assertSame(1, preg_match('/^Location:\s*(\S+)\r?$/mi', $rawHeaders, $matches));

        $location = $matches[1] ?? '';
        self::assertNotSame('', $location);

        return $location;
    }

    private function hitLogContents(): string
    {
        return is_file($this->hitLog) ? (string) file_get_contents($this->hitLog) : '';
    }

    private function waitForPortRelease(): void
    {
        $deadline = microtime(true) + 2.0;

        while (microtime(true) < $deadline) {
            if (!$this->isPortListening()) {
                return;
            }

            usleep(100000);
        }
    }

    private function terminateServer(): void
    {
        $process = $this->process;

        if (!is_resource($process)) {
            return;
        }

        $status = proc_get_status($process);
        $pid = (int) $status['pid'];

        if ($pid > 0) {
            if (PHP_OS_FAMILY === 'Windows') {
                exec('taskkill /F /T /PID ' . $pid . ' 2>NUL');
            } else {
                proc_terminate($process);
            }
        }

        $deadline = microtime(true) + 3.0;

        while (microtime(true) < $deadline) {
            $status = proc_get_status($process);

            if (!$status['running']) {
                return;
            }

            usleep(100000);
        }

        if ($pid > 0 && PHP_OS_FAMILY === 'Windows') {
            exec('taskkill /F /T /PID ' . $pid . ' 2>NUL');
        }

        proc_terminate($process);
    }

    private function isPortListening(): bool
    {
        $socket = @fsockopen('127.0.0.1', $this->port, $errno, $errstr, 0.2);

        if (!is_resource($socket)) {
            return false;
        }

        fclose($socket);

        return true;
    }

    private function listenerPidOnPort(): int
    {
        $output = [];
        exec('netstat -ano | findstr 127.0.0.1:' . (int) $this->port . ' | findstr LISTENING', $output);

        foreach ($output as $line) {
            $parts = preg_split('/\s+/', trim($line));

            if (is_array($parts) && $parts !== []) {
                $pid = (int) end($parts);

                if ($pid > 0) {
                    return $pid;
                }
            }
        }

        return 0;
    }

    private function freePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);

        if ($socket === false) {
            self::fail("Could not allocate a free port: {$errstr}");
        }

        $name = stream_socket_get_name($socket, false);

        fclose($socket);

        return (int) substr((string) $name, strrpos((string) $name, ':') + 1);
    }

    private function startServer(): void
    {
        $command = sprintf(
            '%s -S 127.0.0.1:%d %s',
            escapeshellarg(PHP_BINARY),
            $this->port,
            escapeshellarg(self::ROUTER),
        );

        $env = array_merge(getenv(), ['DNSPIN_HIT_LOG' => $this->hitLog]);
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $this->process = proc_open($command, $descriptors, $this->pipes, null, $env, ['bypass_shell' => true]);

        if (!is_resource($this->process)) {
            self::fail('Could not start the fixture web server.');
        }
    }

    private function waitUntilReady(): void
    {
        $deadline = microtime(true) + 5.0;

        while (microtime(true) < $deadline) {
            $socket = @fsockopen('127.0.0.1', $this->port, $errno, $errstr, 0.1);

            if (is_resource($socket)) {
                fclose($socket);

                return;
            }

            if (!is_resource($this->process)) {
                self::fail('Fixture web server is not running.');
            }

            $status = proc_get_status($this->process);

            if (!$status['running']) {
                $error = stream_get_contents($this->pipes[2]);

                self::fail('Fixture web server exited before becoming ready: ' . (string) $error);
            }

            usleep(100000);
        }

        self::fail('Fixture web server did not become ready in time.');
    }
}
