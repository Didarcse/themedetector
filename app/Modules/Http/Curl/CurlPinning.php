<?php

declare(strict_types=1);

namespace App\Modules\Http\Curl;

use App\Modules\Http\Exceptions\HttpClientException;
use App\Modules\Http\PublicAddressValidator;
use App\Modules\Http\ResolvedDestination;

/**
 * Shared cURL helpers for DNS pinning and connected-peer verification.
 *
 * Every request must use an address set produced by the policy layer. The
 * hostname stays in the URL so the Host header, TLS verification and SNI
 * remain correct; CURLOPT_RESOLVE only supplies the DNS answer cURL must
 * use for this handle. After the transfer, the actual peer IP and port are
 * checked against that same validated set.
 *
 * IPv6 transition-address filtering is deliberately not part of this class:
 * it belongs to the address validator (TD-SSRF-02), not to DNS pinning
 * (TD-SSRF-01).
 */
final class CurlPinning
{
    private function __construct()
    {
    }

    /**
     * Fail closed when the cURL build cannot pin or verify a connection.
     *
     * @throws HttpClientException When pinning support is unavailable.
     */
    public static function assertSupported(): void
    {
        if (
            !defined('CURLOPT_RESOLVE')
            || !defined('CURLINFO_PRIMARY_IP')
            || !defined('CURLINFO_PRIMARY_PORT')
        ) {
            throw new HttpClientException('DNS pinning is not available.');
        }
    }

    /**
     * Independently re-validate every address with the production validator.
     *
     * Transports must not trust the ResolvedDestination alone, and this
     * helper deliberately has no validator parameter. Loopback-capable
     * validators exist only in tests/Support and are never reachable here.
     *
     * @throws HttpClientException When any address is not permitted.
     */
    public static function assertPublicAddresses(ResolvedDestination $destination): void
    {
        $validator = PublicAddressValidator::instance();

        foreach ($destination->addresses() as $address) {
            $canonical = self::canonicalize($address);

            if ($canonical === null || !$validator->isPublic($canonical)) {
                throw new HttpClientException('Destination address is not permitted.');
            }
        }
    }

    /**
     * Build the CURLOPT_RESOLVE entry for a validated hostname destination.
     *
     * Multiple validated addresses are supplied in one entry so cURL has
     * the complete, policy-approved answer for this host and port. IPv6
     * addresses are bracketed as required by libcurl.
     *
     * @throws HttpClientException When the destination cannot be expressed
     *                             as a well-formed resolve entry.
     */
    public static function resolveEntry(ResolvedDestination $destination): string
    {
        $host = $destination->host();

        if (preg_match('/^[a-z0-9.\-:]+$/', $host) !== 1) {
            throw new HttpClientException('Invalid pinning hostname.');
        }

        if (str_contains($host, ':')) {
            $host = '[' . $host . ']';
        }

        $addresses = [];

        foreach ($destination->addresses() as $address) {
            $canonical = self::canonicalize($address);

            if ($canonical === null) {
                throw new HttpClientException('Invalid pinning address.');
            }

            $addresses[] = str_contains($canonical, ':')
                ? '[' . $canonical . ']'
                : $canonical;
        }

        return $host . ':' . $destination->port() . ':' . implode(',', $addresses);
    }

    /**
     * Return whether cURL connected to a validated address and the expected
     * port.
     *
     * @param ResolvedDestination $destination The validated destination.
     * @param mixed               $ip          Raw CURLINFO_PRIMARY_IP value.
     * @param mixed               $port        Raw CURLINFO_PRIMARY_PORT value.
     */
    public static function matchesPeer(
        ResolvedDestination $destination,
        mixed $ip,
        mixed $port,
    ): bool {
        if (!is_string($ip) || $ip === '' || !is_int($port) || $port !== $destination->port()) {
            return false;
        }

        $peer = self::canonicalize($ip);

        if ($peer === null) {
            return false;
        }

        foreach ($destination->addresses() as $address) {
            $expected = self::canonicalize($address);

            if ($expected !== null && hash_equals($expected, $peer)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Canonicalize an IP address for peer comparison.
     *
     * IPv4-mapped IPv6 is reduced to dotted quad, matching the policy
     * layer's canonicalization. IPv4-compatible IPv6 is left in IPv6 form
     * so production validation rejects it.
     *
     * @param string $ip The IP address to canonicalize.
     *
     * @return string|null The canonical address, or null when invalid.
     */
    public static function canonicalize(string $ip): ?string
    {
        $bytes = @inet_pton($ip);

        if ($bytes === false) {
            return null;
        }

        if (strlen($bytes) === 4) {
            $ipv4 = $bytes;
        } elseif (strlen($bytes) === 16) {
            $mapped = substr($bytes, 0, 10) === str_repeat("\0", 10)
                && substr($bytes, 10, 2) === "\xff\xff";

            if ($mapped) {
                $ipv4 = substr($bytes, 12, 4);
            } else {
                $text = inet_ntop($bytes);

                return $text === false ? null : $text;
            }
        } else {
            return null;
        }

        $text = inet_ntop($ipv4);

        return $text === false ? null : $text;
    }
}
