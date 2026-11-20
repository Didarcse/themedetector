<?php

declare(strict_types=1);

namespace Tests\Unit\Http;

use App\Modules\Http\Curl\CurlPinning;
use App\Modules\Http\Exceptions\HttpClientException;
use App\Modules\Http\ProductionDestinationFactory;
use App\Modules\Http\ResolvedDestination;
use PHPUnit\Framework\TestCase;
use Tests\Support\LoopbackDestinationFactory;

/**
 * Unit tests for the shared cURL pinning and peer-verification helpers.
 */
final class CurlPinningTest extends TestCase
{
    public function test_resolve_entry_contains_every_validated_address(): void
    {
        $destination = $this->destination(['93.184.216.34', '2606:4700:4700::1111']);

        self::assertSame(
            'example.com:443:93.184.216.34,[2606:4700:4700::1111]',
            CurlPinning::resolveEntry($destination),
        );
    }

    public function test_resolve_entry_brackets_an_ipv6_literal_host(): void
    {
        $destination = ProductionDestinationFactory::create(
            '2001:4860:4860::8888',
            80,
            ['2001:4860:4860::8888'],
            true,
        );

        self::assertSame(
            '[2001:4860:4860::8888]:80:[2001:4860:4860::8888]',
            CurlPinning::resolveEntry($destination),
        );
    }

    public function test_resolve_entry_uses_only_ipv4_syntax_for_ipv4_addresses(): void
    {
        $destination = $this->destination(['93.184.216.34', '93.184.216.35']);

        self::assertSame(
            'example.com:443:93.184.216.34,93.184.216.35',
            CurlPinning::resolveEntry($destination),
        );
    }

    public function test_resolve_entry_rejects_a_malformed_test_created_host(): void
    {
        $destination = LoopbackDestinationFactory::create('bad host', 443, ['93.184.216.34']);

        $this->expectException(HttpClientException::class);
        $this->expectExceptionMessage('Invalid pinning hostname.');

        CurlPinning::resolveEntry($destination);
    }

    public function test_resolve_entry_rejects_a_malformed_test_created_address(): void
    {
        $destination = LoopbackDestinationFactory::create('example.com', 443, ['not-an-ip']);

        $this->expectException(HttpClientException::class);
        $this->expectExceptionMessage('Invalid pinning address.');

        CurlPinning::resolveEntry($destination);
    }

    public function test_matches_peer_accepts_a_canonical_pinned_ipv4_address_and_port(): void
    {
        $destination = $this->destination(['93.184.216.34']);

        self::assertTrue(CurlPinning::matchesPeer($destination, '93.184.216.34', 443));
        self::assertTrue(CurlPinning::matchesPeer($destination, '::ffff:93.184.216.34', 443));
    }

    public function test_matches_peer_accepts_an_ipv6_pinned_address(): void
    {
        $destination = $this->destination(['2606:4700:4700::1111']);

        self::assertTrue(CurlPinning::matchesPeer($destination, '2606:4700:4700:0:0:0:0:1111', 443));
    }

    public function test_matches_peer_rejects_ipv4_mismatch_and_wrong_port(): void
    {
        $destination = $this->destination(['93.184.216.34']);

        self::assertFalse(CurlPinning::matchesPeer($destination, '8.8.8.8', 443));
        self::assertFalse(CurlPinning::matchesPeer($destination, '93.184.216.34', 80));
    }

    public function test_matches_peer_rejects_ipv6_mismatch_and_wrong_port(): void
    {
        $destination = $this->destination(['2606:4700:4700::1111']);

        self::assertFalse(CurlPinning::matchesPeer($destination, '2606:4700:4700::1112', 443));
        self::assertFalse(CurlPinning::matchesPeer($destination, '2606:4700:4700::1111', 80));
    }

    public function test_matches_peer_rejects_missing_or_malformed_peer_information(): void
    {
        $destination = $this->destination(['93.184.216.34']);

        self::assertFalse(CurlPinning::matchesPeer($destination, false, 443));
        self::assertFalse(CurlPinning::matchesPeer($destination, '93.184.216.34', false));
        self::assertFalse(CurlPinning::matchesPeer($destination, null, null));
        self::assertFalse(CurlPinning::matchesPeer($destination, '', 443));
        self::assertFalse(CurlPinning::matchesPeer($destination, 'not-an-ip', 443));
    }

    public function test_canonicalize_folds_ipv4_mapped_but_not_compatible_addresses(): void
    {
        self::assertSame('127.0.0.1', CurlPinning::canonicalize('::ffff:127.0.0.1'));
        self::assertSame('::8.8.8.8', CurlPinning::canonicalize('::808:808'));
        self::assertSame('::127.0.0.1', CurlPinning::canonicalize('::7f00:1'));
        self::assertSame('::ffff:0:8.8.8.8', CurlPinning::canonicalize('::ffff:0:8.8.8.8'));
        self::assertSame('::1', CurlPinning::canonicalize('0:0:0:0:0:0:0:1'));
        self::assertNull(CurlPinning::canonicalize('not-an-ip'));
    }

    public function test_assert_public_addresses_accepts_public_ipv4_and_ipv6(): void
    {
        $destination = $this->destination(['93.184.216.34', '2606:4700:4700::1111']);

        CurlPinning::assertPublicAddresses($destination);

        self::assertSame(['93.184.216.34', '2606:4700:4700::1111'], $destination->addresses());
    }

    public function test_assert_public_addresses_rejects_test_created_blocked_destinations(): void
    {
        $blocked = [
            '127.0.0.1',
            '10.0.0.5',
            '169.254.169.254',
            '192.88.99.1',
            '::1',
            'fe80::1',
            'fd00::1',
            '64:ff9b::a00:1',
            '::808:808',
        ];

        foreach ($blocked as $address) {
            $destination = LoopbackDestinationFactory::create(
                'example.com',
                443,
                [$address],
            );

            try {
                CurlPinning::assertPublicAddresses($destination);
                self::fail($address . ' must be rejected by the production validator');
            } catch (HttpClientException $exception) {
                self::assertSame('Destination address is not permitted.', $exception->getMessage());
            }
        }
    }

    /**
     * @param non-empty-list<string> $addresses
     */
    private function destination(array $addresses): ResolvedDestination
    {
        return ProductionDestinationFactory::create('example.com', 443, $addresses, false);
    }
}
