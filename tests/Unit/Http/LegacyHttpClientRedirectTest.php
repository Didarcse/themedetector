<?php

declare(strict_types=1);

namespace Tests\Unit\Http;

use App\Modules\Http\HttpClient;
use App\Modules\Http\UrlHostPolicy;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyCurlStub;

/**
 * Focused unit coverage for the legacy HttpClient same-host redirect path.
 *
 * The legacy client has no transport adapter: it calls CurlFactory::create()
 * and native cURL directly. A loopback fixture cannot be used without
 * weakening production validation or peer verification, so this test replaces
 * only cURL I/O at the App\Modules\Http namespace boundary with deterministic
 * scripted responses. The stand-ins are loaded through composer autoload-dev
 * before production classes compile; when inactive they delegate to the real
 * extension functions. The real HttpClient::get() loop, UrlHostPolicy,
 * CurlFactory::create() validation and peer verification all still execute.
 *
 * This test does NOT prove live socket, DNS or TLS behavior, that a real server
 * issued the redirect, or that a real certificate was validated. It does prove
 * that the legacy client re-resolves the same hostname, creates a second
 * CurlFactory handle with a distinct CURLOPT_RESOLVE pin, and verifies the
 * redirected hop against the fresh destination rather than the stale one.
 */
final class LegacyHttpClientRedirectTest extends TestCase
{
    protected function tearDown(): void
    {
        LegacyCurlStub::instance()->reset();

        parent::tearDown();
    }

    public function test_same_host_redirect_re_resolves_and_pins_a_fresh_destination(): void
    {
        $resolutions = [];
        $policy = new UrlHostPolicy(static function (string $host) use (&$resolutions): array {
            $resolutions[] = $host;

            return count($resolutions) === 1 ? ['93.184.216.34'] : ['8.8.8.8'];
        });

        $initialUrl = 'https://example.com/start';
        $finalUrl = 'https://example.com/final';

        LegacyCurlStub::instance()->script([
            [
                'statusCode' => 302,
                'rawHeaders' => "HTTP/1.1 302 Found\r\nLocation: {$finalUrl}\r\n\r\n",
                'body' => '',
                'ip' => '93.184.216.34',
                'port' => 443,
                'url' => $initialUrl,
            ],
            [
                'statusCode' => 200,
                'rawHeaders' => "HTTP/1.1 200 OK\r\nContent-Type: text/plain\r\n\r\n",
                'body' => 'fresh',
                'ip' => '8.8.8.8',
                'port' => 443,
                'url' => $finalUrl,
            ],
        ]);

        $response = (new HttpClient($policy))->get($initialUrl);
        $snapshot = LegacyCurlStub::instance()->snapshot();

        self::assertSame(200, $response->statusCode());
        self::assertSame('fresh', $response->body());
        self::assertSame($finalUrl, $response->finalUrl());
        self::assertSame(['example.com', 'example.com'], $resolutions);
        self::assertSame(
            2,
            $snapshot['exchanges'],
            'Both redirect hops must pass through the legacy HttpClient and CurlFactory path.',
        );
        self::assertSame([$initialUrl, $finalUrl], $snapshot['urls']);
        self::assertSame([
            ['example.com:443:93.184.216.34'],
            ['example.com:443:8.8.8.8'],
        ], $snapshot['resolveEntries'], 'Each hop must receive its own CurlFactory pin.');
        self::assertNotSame($snapshot['resolveEntries'][0], $snapshot['resolveEntries'][1]);
    }
}
