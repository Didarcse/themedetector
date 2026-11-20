<?php

declare(strict_types=1);

namespace Tests\Unit\Http;

use App\Modules\Http\Curl\CurlPinning;
use App\Modules\Http\ProductionDestinationFactory;
use App\Modules\Http\ResolvedDestination;
use App\Modules\Http\UrlHostPolicy;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Tests\Support\LoopbackDestinationFactory;

/**
 * Tests for the production destination factory's construction guardrails.
 */
final class ResolvedDestinationTest extends TestCase
{
    public function test_production_factory_accepts_public_addresses_and_canonicalizes_them(): void
    {
        $destination = ProductionDestinationFactory::create(
            'example.com',
            443,
            ['93.184.216.34', '::ffff:93.184.216.35', '93.184.216.34'],
            false,
        );

        self::assertSame(['93.184.216.34', '93.184.216.35'], $destination->addresses());
        self::assertSame('example.com', $destination->host());
        self::assertSame(443, $destination->port());
        self::assertFalse($destination->isIpLiteral());
    }

    public function test_production_factory_rejects_every_blocked_address_family(): void
    {
        $blocked = [
            '127.0.0.1',
            '10.0.0.1',
            '169.254.169.254',
            '192.88.99.1',
            '::1',
            'fe80::1',
            'fd00::1',
            '64:ff9b::a00:1',
            '::ffff:127.0.0.1',
            '::808:808',
        ];

        foreach ($blocked as $address) {
            try {
                ProductionDestinationFactory::create('example.com', 443, [$address], false);
                self::fail($address . ' must be rejected by the production factory');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Destination address is not permitted.', $exception->getMessage());
            }
        }
    }

    public function test_production_factory_rejects_a_mixed_set_with_one_blocked_address(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Destination address is not permitted.');

        ProductionDestinationFactory::create(
            'example.com',
            443,
            ['93.184.216.34', '10.0.0.5', '2606:4700:4700::1111'],
            false,
        );
    }

    public function test_test_only_factory_can_create_a_loopback_destination(): void
    {
        $destination = LoopbackDestinationFactory::create('localhost', 8080, ['127.0.0.1'], true);

        self::assertSame(['127.0.0.1'], $destination->addresses());
        self::assertSame('localhost', $destination->host());
        self::assertSame(8080, $destination->port());
        self::assertTrue($destination->isIpLiteral());
    }

    public function test_rejects_empty_address_set(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid validated destination.');

        ProductionDestinationFactory::create('example.com', 443, [], false);
    }

    public function test_rejects_malformed_host(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid validated destination host.');

        ProductionDestinationFactory::create("bad host\r\n", 443, ['93.184.216.34'], false);
    }

    public function test_rejects_malformed_address(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid validated destination address.');

        ProductionDestinationFactory::create('example.com', 443, ['not-an-ip'], false);
    }

    public function test_rejects_out_of_range_port(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid validated destination.');

        ProductionDestinationFactory::create('example.com', 70000, ['93.184.216.34'], false);
    }

    public function test_rejects_a_hostname_marked_as_an_ip_literal(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('IP-literal flag does not match host.');

        ProductionDestinationFactory::create('example.com', 443, ['93.184.216.34'], true);
    }

    public function test_rejects_an_ip_literal_host_marked_as_a_hostname(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('IP-literal flag does not match host.');

        ProductionDestinationFactory::create('8.8.8.8', 443, ['8.8.8.8'], false);
    }

    public function test_rejects_an_ip_literal_host_when_addresses_disagree(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('IP-literal host address is not in the validated address set.');

        ProductionDestinationFactory::create('8.8.8.8', 443, ['93.184.216.34'], true);
    }

    public function test_ip_literal_host_accepts_a_canonical_equivalent_address(): void
    {
        $destination = ProductionDestinationFactory::create(
            '::ffff:8.8.8.8',
            443,
            ['8.8.8.8'],
            true,
        );

        self::assertTrue($destination->isIpLiteral());
        self::assertSame('8.8.8.8', $destination->addresses()[0]);
    }

    public function test_ip_literal_host_rejects_ipv4_compatible_form_even_with_a_public_address(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('IP-literal host address is not in the validated address set.');

        ProductionDestinationFactory::create('::808:808', 443, ['8.8.8.8'], true);
    }

    public function test_forged_ip_literal_flag_cannot_skip_dns_pinning_for_a_hostname(): void
    {
        $policy = new UrlHostPolicy(static fn (string $host): array => ['93.184.216.34']);
        $destination = $policy->resolveDestination('https://example.com/');

        self::assertFalse($destination->isIpLiteral());
        self::assertSame('example.com:443:93.184.216.34', CurlPinning::resolveEntry($destination));

        try {
            ProductionDestinationFactory::create('example.com', 443, ['93.184.216.34'], true);
            self::fail('A hostname must never be accepted as an IP literal.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('IP-literal flag does not match host.', $exception->getMessage());
        }
    }
}
