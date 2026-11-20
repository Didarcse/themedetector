<?php

declare(strict_types=1);

namespace App\Tests\Unit\Http;

use App\Modules\Http\PublicAddressValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * IANA-registry-driven coverage for PublicAddressValidator.
 *
 * The boundary cases mirror the current IANA IPv6 Special-Purpose Address
 * Registry: global unicast is limited to 2000::/3, specific non-globally
 * reachable prefixes are rejected, and 2001::/23 is allowed only through its
 * more specific globally reachable entries.
 */
final class PublicAddressValidatorTest extends TestCase
{
    public function test_returns_same_singleton_instance(): void
    {
        self::assertSame(
            PublicAddressValidator::instance(),
            PublicAddressValidator::instance(),
        );
    }

    public function test_accepts_public_ipv4_address(): void
    {
        self::assertTrue(PublicAddressValidator::instance()->isPublic('8.8.8.8'));
    }

    public function test_accepts_public_ipv6_address(): void
    {
        self::assertTrue(PublicAddressValidator::instance()->isPublic('2001:4860:4860::8888'));
    }

    public function test_rejects_private_and_loopback_addresses(): void
    {
        $validator = PublicAddressValidator::instance();

        self::assertFalse($validator->isPublic('127.0.0.1'));
        self::assertFalse($validator->isPublic('10.0.0.1'));
        self::assertFalse($validator->isPublic('192.168.1.1'));
        self::assertFalse($validator->isPublic('192.88.99.1'));
        self::assertFalse($validator->isPublic('::1'));
    }

    public function test_rejects_invalid_ip_address(): void
    {
        self::assertFalse(PublicAddressValidator::instance()->isPublic('not-an-ip'));
    }

    public function test_rejects_transition_addresses_with_private_embedded_ipv4(): void
    {
        $validator = PublicAddressValidator::instance();

        $blocked = [
            '64:ff9b::a00:1',
            '2002:a00:1::',
            '2001:0:808:808::f5ff:fefe',
            '2001:0:a00:1::7777:7777',
            '2001:4860:4860::5efe:a00:1',
            '2001:4860:4860::200:5efe:a00:1',
            '::ffff:0:a00:1',
        ];

        foreach ($blocked as $ip) {
            self::assertFalse($validator->isPublic($ip), $ip . ' must be rejected');
        }
    }

    #[DataProvider('transitionAddressProvider')]
    public function test_transition_address_classification(string $ip, bool $expectedPublic): void
    {
        $this->assertClassification($ip, $expectedPublic);
    }

    #[DataProvider('globalUnicastBoundaryProvider')]
    public function test_ipv6_global_unicast_boundary(string $ip, bool $expectedPublic): void
    {
        $this->assertClassification($ip, $expectedPublic);
    }

    #[DataProvider('ietfProtocolAssignmentBoundaryProvider')]
    public function test_ietf_protocol_assignment_boundary(string $ip, bool $expectedPublic): void
    {
        $this->assertClassification($ip, $expectedPublic);
    }

    #[DataProvider('embeddedIpv4BoundaryProvider')]
    public function test_embedded_ipv4_transition_boundary(string $ip, bool $expectedPublic): void
    {
        $this->assertClassification($ip, $expectedPublic);
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function transitionAddressProvider(): iterable
    {
        yield 'well-known NAT64 with public IPv4' => ['64:ff9b::808:808', true];
        yield 'local-use NAT64 is not globally reachable' => ['64:ff9b:1::808:808', false];
        yield 'outside NAT64 prefixes is outside 2000::/3' => ['64:ff9c::a00:1', false];
        yield 'IPv4-translated with public IPv4' => ['::ffff:0:808:808', true];
        yield '6to4 with public IPv4' => ['2002:808:808::', true];
        yield 'Teredo with public server and client' => ['2001:0:101:101::f7f7:f7f7', true];
        yield 'ISATAP with public IPv4' => ['2001:4860:4860::5efe:808:808', true];
        yield 'mapped public IPv4' => ['::ffff:8.8.8.8', true];
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function globalUnicastBoundaryProvider(): iterable
    {
        yield 'last before 2000::/3' => ['1fff:ffff:ffff:ffff:ffff:ffff:ffff:ffff', false];
        yield 'first inside 2000::/3' => ['2000::1', true];
        yield 'last inside 2000::/3' => ['3fff:ffff:ffff:ffff:ffff:ffff:ffff:fffe', true];
        yield 'first inside 4000::/3' => ['4000::1', false];

        yield 'last before 100::/64' => ['00ff:ffff:ffff:ffff:ffff:ffff:ffff:ffff', false];
        yield 'last inside 100::/64' => ['100::ffff:ffff:ffff:ffff', false];
        yield 'first inside 100:0:0:1::/64' => ['100:0:0:1::', false];
        yield 'last inside 100:0:0:1::/64' => ['100:0:0:1:ffff:ffff:ffff:ffff', false];
        yield 'after dummy prefix' => ['100:0:0:2::', false];

        yield 'last before 3fff::/20' => ['3ffe:ffff:ffff:ffff:ffff:ffff:ffff:ffff', true];
        yield 'first inside 3fff::/20' => ['3fff::1', false];
        yield 'last inside 3fff::/20' => ['3fff:fff:ffff:ffff:ffff:ffff:ffff:ffff', false];
        yield 'first after 3fff::/20' => ['3fff:1000::1', true];

        yield 'outside global unicast before 5f00::/16' => ['5eff:ffff:ffff:ffff:ffff:ffff:ffff:ffff', false];
        yield 'first inside 5f00::/16' => ['5f00::1', false];
        yield 'last inside 5f00::/16' => ['5f00:ffff:ffff:ffff:ffff:ffff:ffff:ffff', false];
        yield 'outside global unicast after 5f00::/16' => ['5f01::1', false];

        yield 'last before local-use NAT64' => ['64:ff9a:ffff:ffff:ffff:ffff:ffff:ffff', false];
        yield 'first inside local-use NAT64' => ['64:ff9b:1::808:808', false];
        yield 'last inside local-use NAT64' => ['64:ff9b:1:ffff:ffff:ffff:ffff:ffff', false];
        yield 'first after local-use NAT64' => ['64:ff9b:2::808:808', false];

        yield 'globally reachable AS112 prefix' => ['2620:4f:8000::1', true];
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function ietfProtocolAssignmentBoundaryProvider(): iterable
    {
        yield 'last before 2001::/23' => ['2000:ffff:ffff:ffff:ffff:ffff:ffff:ffff', true];
        yield 'first Teredo address' => ['2001::', false];
        yield 'last Teredo address' => ['2001:0:ffff:ffff:ffff:ffff:ffff:ffff', false];

        yield 'before 2001:1::1/128' => ['2001:1::', false];
        yield 'inside 2001:1::1/128' => ['2001:1::1', true];
        yield 'inside 2001:1::2/128' => ['2001:1::2', true];
        yield 'inside 2001:1::3/128' => ['2001:1::3', true];
        yield 'after 2001:1::3/128' => ['2001:1::4', false];
        yield 'last before benchmarking' => ['2001:1:ffff:ffff:ffff:ffff:ffff:ffff', false];

        yield 'first inside benchmarking' => ['2001:2::1', false];
        yield 'last inside benchmarking' => ['2001:2:ffff:ffff:ffff:ffff:ffff:ffff', false];
        yield 'first inside AMT' => ['2001:3::', true];
        yield 'last inside AMT' => ['2001:3:ffff:ffff:ffff:ffff:ffff:ffff', true];
        yield 'after AMT' => ['2001:4::1', false];

        yield 'before AS112-v6' => ['2001:4:111:ffff:ffff:ffff:ffff:ffff', false];
        yield 'first inside AS112-v6' => ['2001:4:112::1', true];
        yield 'last inside AS112-v6' => ['2001:4:112:ffff:ffff:ffff:ffff:ffff', true];
        yield 'after AS112-v6' => ['2001:4:113::1', false];

        yield 'before deprecated ORCHID' => ['2001:f:ffff:ffff:ffff:ffff:ffff:ffff', false];
        yield 'first inside deprecated ORCHID' => ['2001:10::1', false];
        yield 'last inside deprecated ORCHID' => ['2001:1f:ffff:ffff:ffff:ffff:ffff:ffff', false];
        yield 'first inside ORCHIDv2' => ['2001:20::1', true];
        yield 'last inside ORCHIDv2' => ['2001:2f:ffff:ffff:ffff:ffff:ffff:ffff', true];
        yield 'first inside DETs' => ['2001:30::1', true];
        yield 'last inside DETs' => ['2001:3f:ffff:ffff:ffff:ffff:ffff:ffff', true];
        yield 'after DETs' => ['2001:40::1', false];

        yield 'before documentation prefix' => ['2001:db7::1', true];
        yield 'first inside documentation prefix' => ['2001:db8::1', false];
        yield 'last inside documentation prefix' => ['2001:db8:ffff:ffff:ffff:ffff:ffff:ffff', false];
        yield 'after documentation prefix' => ['2001:db9::1', true];
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function embeddedIpv4BoundaryProvider(): iterable
    {
        yield 'NAT64 last inside /96 with public IPv4' => ['64:ff9b::808:808', true];
        yield 'NAT64 first outside /96 with public IPv4' => ['64:ff9b:0:0:1:0:808:808', false];
        yield 'NAT64 private IPv4' => ['64:ff9b::a00:1', false];

        yield 'mapped public IPv4' => ['::ffff:8.8.8.8', true];
        yield 'mapped private IPv4' => ['::ffff:10.0.0.1', false];
        yield 'outside mapped prefix with public IPv4' => ['::fffe:8.8.8.8', false];

        yield 'IPv4-compatible with public IPv4 is rejected' => ['::808:808', false];
        yield 'IPv4-compatible with private IPv4 is rejected' => ['::a00:1', false];

        yield 'translated public IPv4' => ['::ffff:0:808:808', true];
        yield 'translated private IPv4' => ['::ffff:0:a00:1', false];
        yield 'outside translated prefix with public IPv4' => ['::fffe:0:808:808', false];

        yield '6to4 last inside with public IPv4' => ['2002:808:808::1', true];
        yield '6to4 last inside with private IPv4' => ['2002:a00:1::1', false];
        yield '6to4 first outside with public IPv4' => ['2003:808:808::1', true];
        yield '6to4 first outside with private-looking bytes' => ['2003:a00:1::1', true];

        yield 'Teredo public server and client' => ['2001:0:101:101::f7f7:f7f7', true];
        yield 'Teredo private server' => ['2001:0:a00:1::f7f7:f7f7', false];
        yield 'Teredo private client' => ['2001:0:808:808::f5ff:fefe', false];
        yield 'Teredo first outside prefix' => ['2001:1:101:101::f7f7:f7f7', false];

        yield 'ISATAP 0000:5efe public IPv4' => ['2001:4860:4860::5efe:808:808', true];
        yield 'ISATAP 0000:5efe private IPv4' => ['2001:4860:4860::5efe:a00:1', false];
        yield 'ISATAP 0200:5efe public IPv4' => ['2001:4860:4860::200:5efe:808:808', true];
        yield 'ISATAP 0200:5efe private IPv4' => ['2001:4860:4860::200:5efe:a00:1', false];
        yield 'ISATAP outside global unicast' => ['4001:4860:4860::5efe:808:808', false];
        yield 'ISATAP in documentation prefix' => ['2001:db8::5efe:808:808', false];
        yield 'ISATAP in benchmarking prefix' => ['2001:2::5efe:808:808', false];
        yield 'ISATAP in globally reachable IETF prefix' => ['2001:3::5efe:808:808', true];
    }

    private function assertClassification(string $ip, bool $expectedPublic): void
    {
        self::assertSame(
            $expectedPublic,
            PublicAddressValidator::instance()->isPublic($ip),
            $ip . ' classification must match the IANA-based policy',
        );
    }
}
