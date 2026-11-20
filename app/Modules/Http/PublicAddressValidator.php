<?php

declare(strict_types=1);

namespace App\Modules\Http;

/**
 * Production validator for publicly routable IP addresses.
 *
 * IPv6 classification follows the current IANA IPv6 Special-Purpose Address
 * Registry (last updated 2025-10-09):
 *
 * - Generic candidates must fall in the 2000::/3 global-unicast range. This
 *   rejects newer/reserved space such as 4000::/3, discarding/dummy prefixes
 *   near 100::/64, and local-use NAT64 at 64:ff9b:1::/48.
 * - Non-globally-reachable special-purpose prefixes are rejected explicitly,
 *   including 2001:db8::/32, 3fff::/20 and 5f00::/16.
 * - The parent 2001::/23 allocation is not globally reachable except where a
 *   more specific IANA entry says otherwise, so only those specific globally
 *   reachable entries are allowed; the parent is not blanket-blocked.
 * - Embedded-IPv4 transition mechanisms are narrow exceptions with their own
 *   checks: IPv4-mapped/translated, well-known NAT64 64:ff9b::/96, 6to4,
 *   Teredo and ISATAP remain accepted only when the embedded IPv4 is public.
 *   Deprecated IPv4-compatible IPv6 (::/96) is not an exception.
 */
final class PublicAddressValidator implements AddressValidator
{
    /** Well-known NAT64 prefix 64:ff9b::/96 as 12 leading address bytes. */
    private const NAT64_WELL_KNOWN_PREFIX = "\x00\x64\xff\x9b\x00\x00\x00\x00\x00\x00\x00\x00";

    /** IPv4-translated prefix ::ffff:0:0/96 as 12 leading address bytes. */
    private const IPV4_TRANSLATED_PREFIX = "\x00\x00\x00\x00\x00\x00\x00\x00\xff\xff\x00\x00";

    /** 6to4 prefix 2002::/16 as two leading address bytes. */
    private const SIXTOFOUR_PREFIX = "\x20\x02";

    /** Teredo prefix 2001::/32 as four leading address bytes. */
    private const TEREDO_PREFIX = "\x20\x01\x00\x00";

    /** Global-unicast prefix 2000::/3 (top three bits 001). */
    private const GLOBAL_UNICAST_PREFIX = "\x20";

    /** IETF protocol assignments parent prefix 2001::/23. */
    private const IETF_PROTOCOL_ASSIGNMENTS_PREFIX = "\x20\x01\x00";

    /**
     * IANA entries inside 2001::/23 whose Globally Reachable field is True.
     *
     * @var list<array{string, int}>
     */
    private const GLOBALLY_REACHABLE_IETF_PREFIXES = [
        ["\x20\x01\x00\x01\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x01", 128],
        ["\x20\x01\x00\x01\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x02", 128],
        ["\x20\x01\x00\x01\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x03", 128],
        ["\x20\x01\x00\x03", 32],
        ["\x20\x01\x00\x04\x01\x12", 48],
        ["\x20\x01\x00\x20", 28],
        ["\x20\x01\x00\x30", 28],
    ];

    /**
     * Special-purpose prefixes that IANA marks as not globally reachable.
     *
     * The 100::/64 and 100:0:0:1::/64 entries are also outside 2000::/3, but
     * are listed here to keep the IANA basis explicit.
     *
     * @var list<array{string, int}>
     */
    private const NON_GLOBALLY_REACHABLE_PREFIXES = [
        ["\x00\x64\xff\x9b\x00\x01", 48],
        ["\x01\x00\x00\x00\x00\x00\x00\x00", 64],
        ["\x01\x00\x00\x00\x00\x00\x00\x01", 64],
        ["\x20\x01\x0d\xb8", 32],
        ["\x3f\xff\x00", 20],
        ["\x5f\x00", 16],
        ["\xfc", 7],
        ["\xfe\x80", 10],
        ["\xff", 8],
    ];

    private static ?self $instance = null;

    private function __construct()
    {
    }

    public static function instance(): self
    {
        return self::$instance ??= new self();
    }

    public function isPublic(string $ip): bool
    {
        $bytes = @inet_pton($ip);

        if ($bytes === false) {
            return false;
        }

        if (strlen($bytes) === 4) {
            return $this->isPublicIpv4($ip);
        }

        if (strlen($bytes) !== 16) {
            return false;
        }

        // IPv4-mapped IPv6 is an explicit embedded-IPv4 exception. Deprecated
        // IPv4-compatible IPv6 (::/96) is not; it falls through to isPublicIpv6()
        // and is rejected because it is outside 2000::/3.
        $mapped = substr($bytes, 0, 10) === str_repeat("\0", 10)
            && substr($bytes, 10, 2) === "\xff\xff";

        if ($mapped) {
            $ipv4 = inet_ntop(substr($bytes, 12, 4));

            return $ipv4 !== false && $this->isPublicIpv4($ipv4);
        }

        return $this->isPublicIpv6($bytes);
    }

    private function isPublicIpv4(string $ip): bool
    {
        $num = ip2long($ip);

        if ($num === false) {
            return false;
        }

        $num &= 0xffffffff;

        if (
            ($num >> 24) === 0
            || ($num & 0xff000000) === 0x7f000000
            || ($num & 0xff000000) === 0x0a000000
            || ($num & 0xffc00000) === 0x64400000
            || ($num & 0xffff0000) === 0xa9fe0000
            || ($num & 0xfff00000) === 0xac100000
            || ($num & 0xffff0000) === 0xc0a80000
            || ($num & 0xffffff00) === 0xc0000000
            || ($num & 0xffffff00) === 0xc0000200
            || ($num & 0xffffff00) === 0xc0586300
            || ($num & 0xfffe0000) === 0xc6120000
            || ($num & 0xffffff00) === 0xc6336400
            || ($num & 0xffffff00) === 0xcb007100
            || ($num & 0xf0000000) === 0xe0000000
            || ($num & 0xf0000000) === 0xf0000000
            || $num === 0xffffffff
        ) {
            return false;
        }

        return true;
    }

    private function isPublicIpv6(string $bytes): bool
    {
        // IPv4-translated IPv6: ::ffff:0:0/96. Explicit exception outside
        // 2000::/3; only the embedded IPv4 address is trusted.
        if (substr($bytes, 0, 12) === self::IPV4_TRANSLATED_PREFIX) {
            return $this->isPublicEmbeddedIpv4($bytes, 12);
        }

        // Well-known NAT64 prefix: 64:ff9b::/96. Explicit exception outside
        // 2000::/3; IANA marks it globally reachable.
        if (substr($bytes, 0, 12) === self::NAT64_WELL_KNOWN_PREFIX) {
            return $this->isPublicEmbeddedIpv4($bytes, 12);
        }

        // 6to4: 2002::/16; embedded IPv4 occupies bytes 2-5.
        if (substr($bytes, 0, 2) === self::SIXTOFOUR_PREFIX) {
            return $this->isPublicEmbeddedIpv4($bytes, 2);
        }

        // Teredo: server IPv4 is bytes 4-7; client IPv4 is XOR-obfuscated.
        if (substr($bytes, 0, 4) === self::TEREDO_PREFIX) {
            return $this->isPublicEmbeddedIpv4($bytes, 4)
                && $this->isPublicObfuscatedEmbeddedIpv4($bytes, 12);
        }

        if ($this->matchesAnyPrefix($bytes, self::NON_GLOBALLY_REACHABLE_PREFIXES)) {
            return false;
        }

        if (!$this->matchesPrefix($bytes, self::GLOBAL_UNICAST_PREFIX, 3)) {
            return false;
        }

        // IANA marks 2001::/23 as not globally reachable "unless allowed by a
        // more specific allocation". Keep the specific globally reachable
        // entries; reject the rest of the parent allocation.
        if (
            $this->matchesPrefix($bytes, self::IETF_PROTOCOL_ASSIGNMENTS_PREFIX, 23)
            && !$this->matchesAnyPrefix($bytes, self::GLOBALLY_REACHABLE_IETF_PREFIXES)
        ) {
            return false;
        }

        // ISATAP: embedded IPv4 follows the interface identifier marker. It is
        // checked only inside an allowed global-unicast prefix so a private
        // prefix cannot reuse the transition mechanism.
        if (
            substr($bytes, 8, 4) === "\x00\x00\x5e\xfe"
            || substr($bytes, 8, 4) === "\x02\x00\x5e\xfe"
        ) {
            return $this->isPublicEmbeddedIpv4($bytes, 12);
        }

        return true;
    }

    private function isPublicEmbeddedIpv4(string $bytes, int $offset): bool
    {
        $embedded = inet_ntop(substr($bytes, $offset, 4));

        return $embedded !== false && $this->isPublicIpv4($embedded);
    }

    private function isPublicObfuscatedEmbeddedIpv4(string $bytes, int $offset): bool
    {
        $embedded = inet_ntop(
            substr($bytes, $offset, 4) ^ str_repeat("\xff", 4),
        );

        return $embedded !== false && $this->isPublicIpv4($embedded);
    }

    /**
     * @param list<array{string, int}> $prefixes
     */
    private function matchesAnyPrefix(string $bytes, array $prefixes): bool
    {
        foreach ($prefixes as [$prefix, $prefixLength]) {
            if ($this->matchesPrefix($bytes, $prefix, $prefixLength)) {
                return true;
            }
        }

        return false;
    }

    private function matchesPrefix(string $bytes, string $prefix, int $prefixLength): bool
    {
        $wholeBytes = intdiv($prefixLength, 8);

        if (substr($bytes, 0, $wholeBytes) !== substr($prefix, 0, $wholeBytes)) {
            return false;
        }

        $remainingBits = $prefixLength % 8;

        if ($remainingBits === 0) {
            return true;
        }

        $mask = (0xff << (8 - $remainingBits)) & 0xff;

        return (ord($bytes[$wholeBytes]) & $mask) === (ord($prefix[$wholeBytes]) & $mask);
    }
}
