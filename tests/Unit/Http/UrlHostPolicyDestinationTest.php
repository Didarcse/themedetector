<?php

declare(strict_types=1);

namespace Tests\Unit\Http;

use App\Modules\Http\Exceptions\HttpClientException;
use App\Modules\Http\ResolvedDestination;
use App\Modules\Http\UrlHostPolicy;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for the policy layer's validated-destination contract.
 */
final class UrlHostPolicyDestinationTest extends TestCase
{
    public function test_resolves_a_hostname_once_per_call_and_returns_every_validated_address(): void
    {
        $calls = 0;
        $policy = new UrlHostPolicy(static function (string $host) use (&$calls): array {
            $calls++;

            self::assertSame('example.com', $host);

            return ['93.184.216.34', '2606:4700:4700::1111', '93.184.216.34'];
        });

        $destination = $policy->resolveDestination('https://example.com/path');

        self::assertSame(1, $calls);
        self::assertSame('example.com', $destination->host());
        self::assertSame(443, $destination->port());
        self::assertFalse($destination->isIpLiteral());
        self::assertSame(['93.184.216.34', '2606:4700:4700::1111'], $destination->addresses());
    }

    public function test_consecutive_resolutions_are_fresh_and_can_return_different_addresses(): void
    {
        $calls = 0;
        $policy = new UrlHostPolicy(static function (string $host) use (&$calls): array {
            $calls++;
            self::assertSame('example.com', $host);

            return $calls === 1 ? ['93.184.216.34'] : ['8.8.8.8'];
        });

        $first = $policy->resolveDestination('https://example.com/first');
        $second = $policy->resolveDestination('https://example.com/second');

        self::assertSame(2, $calls);
        self::assertNotSame($first, $second);
        self::assertSame(['93.184.216.34'], $first->addresses());
        self::assertSame(['8.8.8.8'], $second->addresses());
    }

    public function test_uses_http_port_80_by_default_and_preserves_an_explicit_port(): void
    {
        $policy = $this->policy();

        self::assertSame(80, $policy->resolveDestination('http://example.com/')->port());
        self::assertSame(8443, $policy->resolveDestination('https://example.com:8443/')->port());
    }

    public function test_ip_literal_destination_does_not_trigger_a_dns_lookup(): void
    {
        $calls = 0;
        $policy = new UrlHostPolicy(static function (string $host) use (&$calls): array {
            $calls++;

            return [];
        });

        $destination = $policy->resolveDestination('http://[2001:4860:4860::8888]:8080/');

        self::assertSame(0, $calls);
        self::assertTrue($destination->isIpLiteral());
        self::assertSame(['2001:4860:4860::8888'], $destination->addresses());
        self::assertSame(8080, $destination->port());
    }

    public function test_mapped_ipv6_literal_is_canonicalized_to_ipv4(): void
    {
        $destination = $this->policy()->resolveDestination('http://[::ffff:8.8.8.8]/');

        self::assertSame(['8.8.8.8'], $destination->addresses());
        self::assertTrue($destination->isIpLiteral());
    }

    public function test_ipv4_compatible_literal_is_not_folded_to_ipv4(): void
    {
        $this->expectException(HttpClientException::class);
        $this->expectExceptionMessage('Invalid URL.');

        $this->policy()->resolveDestination('http://[::808:808]/');
    }

    public function test_encoded_public_ip_literal_uses_the_canonical_host(): void
    {
        $destination = $this->policy()->resolveDestination('http://0x08080808/');

        self::assertTrue($destination->isIpLiteral());
        self::assertSame('8.8.8.8', $destination->host());
        self::assertSame(['8.8.8.8'], $destination->addresses());
    }

    public function test_rejects_a_hostname_when_any_resolved_address_is_private(): void
    {
        $policy = new UrlHostPolicy(static fn (string $host): array => ['93.184.216.34', '10.0.0.5']);

        $this->expectException(HttpClientException::class);
        $this->expectExceptionMessage('Invalid URL.');

        $policy->resolveDestination('https://example.com/');
    }

    public function test_rejects_an_unclassifiable_resolved_address(): void
    {
        $policy = new UrlHostPolicy(static fn (string $host): array => ['not-an-ip']);

        $this->expectException(HttpClientException::class);
        $this->expectExceptionMessage('Invalid URL.');

        $policy->resolveDestination('https://example.com/');
    }

    public function test_rejects_a_hostname_without_dns_answers(): void
    {
        $policy = new UrlHostPolicy(static fn (string $host): array => []);

        self::assertFalse($policy->isAllowed('https://example.com/'));

        $this->expectException(HttpClientException::class);

        $policy->resolveDestination('https://example.com/');
    }

    public function test_is_allowed_still_returns_true_for_a_public_destination(): void
    {
        $policy = $this->policy();

        self::assertTrue($policy->isAllowed('https://example.com/'));
        self::assertInstanceOf(
            ResolvedDestination::class,
            $policy->resolveDestination('https://example.com/'),
        );
    }

    private function policy(): UrlHostPolicy
    {
        return new UrlHostPolicy(static fn (string $host): array => ['93.184.216.34']);
    }
}
