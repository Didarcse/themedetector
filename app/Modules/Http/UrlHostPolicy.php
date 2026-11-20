<?php

declare(strict_types=1);

namespace App\Modules\Http;

use App\Modules\Http\Exceptions\HttpClientException;
use App\Modules\Http\Exceptions\SsrfBlockedException;
use Closure;

/**
 * SSRF-safe destination policy for every outbound HTTP request.
 *
 * UrlHostPolicy decides whether an absolute URL may be fetched by the
 * detection service. Only public HTTP/HTTPS destinations are allowed by
 * default: loopback, private, link-local, multicast, reserved, and
 * documentation address ranges are rejected, along with encoded
 * representations of them (decimal integer, hexadecimal, and octal IPv4
 * forms, IPv4-mapped IPv6, and scope-zone IPv6). Deprecated IPv4-compatible
 * IPv6 is rejected rather than folded to IPv4.
 * Hostnames are resolved through an injectable resolver for deterministic
 * tests, but every resolver answer is still passed through the fixed
 * production validator. A resolver cannot enable loopback or private
 * destinations; destinations that cannot be safely classified fail closed.
 *
 * The policy is deterministic, dependency-free, and reusable. It performs
 * no network activity of its own: hostname resolution is delegated to the
 * injected resolver (the real DNS by default) so callers stay in control
 * of when and how lookups happen.
 *
 * Responsibilities:
 *
 * - Validate that the URL scheme is exactly http or https.
 * - Parse and normalize the host safely, rejecting malformed or
 *   non-ASCII hosts.
 * - Normalize IP representations to a canonical address.
 * - Reject loopback, private, link-local, and other non-public ranges for
 *   both IPv4 and IPv6.
 * - Reject IPv4-mapped private/loopback IPv6 and encoded IPv4 forms.
 * - Reject localhost and internal hostnames when they resolve to a
 *   blocked address.
 * - Fail closed when the destination cannot be safely classified.
 *
 * Design philosophy:
 *
 * - Single Responsibility Principle: this is the destination policy only.
 *   It performs no requests, no redirect handling, and no response
 *   processing.
 * - Dependency Inversion: hostname resolution is injected, never called
 *   statically, so the policy is fully testable and deterministic. The
 *   injected resolver supplies candidate addresses only; it cannot change
 *   the fixed public-address policy.
 * - Fail closed: any host that cannot be parsed, resolved, or classified
 *   is rejected rather than accepted.
 * - Stateless: no resolution result is retained between calls.
 *
 * DNS rebinding (TD-SSRF-01):
 *
 * - Each resolveDestination() call resolves a hostname exactly once through
 *   the injected resolver, validates every returned address, and returns a
 *   new immutable ResolvedDestination that the transport pins for that hop.
 *   The transport must not resolve the hostname again. No DNS answer is
 *   reused across requests or redirect hops.
 * - This pinning does not by itself solve IPv6 transition-address bypasses;
 *   those are handled independently by the address validator (TD-SSRF-02).
 */
final class UrlHostPolicy
{
    private Closure $resolver;

    /**
     * @param (callable(string): list<string>)|null $resolver Maps a
     *                                                         hostname to
     *                                                         its resolved
     *                                                         IP addresses.
     *                                                         Defaults to
     *                                                         the system
     *                                                         resolver.
     */
    public function __construct(?callable $resolver = null)
    {
        $this->resolver = $resolver !== null
            ? Closure::fromCallable($resolver)
            : Closure::fromCallable(fn (string $host): array => $this->resolveDns($host));
    }

    /**
     * Return whether the given absolute URL may be fetched.
     *
     * The scheme must be exactly http or https, and the destination must
     * classify as a public address (for IP literals) or resolve to only
     * public addresses (for hostnames). Any other outcome — unsupported
     * scheme, empty or malformed host, blocked or unclassifiable address —
     * returns false.
     *
     * @param string $url The absolute URL to classify.
     *
     * @return bool True when the destination is safe to fetch.
     */
    public function isAllowed(string $url): bool
    {
        try {
            $this->resolveDestination($url);
        } catch (HttpClientException) {
            return false;
        }

        return true;
    }

    /**
     * Resolve and validate a URL into an immutable, pinnable destination.
     *
     * Every call resolves a hostname once; every resolved address is
     * canonicalized and validated before it is returned. No DNS answer is
     * cached or reused by a later call or redirect hop. IP literals are
     * returned without a DNS lookup. Any scheme, host, port, or address that
     * cannot be classified safely fails closed.
     *
     * @param string $url The absolute URL to resolve.
     *
     * @return ResolvedDestination The validated destination.
     *
     * @throws HttpClientException When the destination is unsafe or invalid.
     */
    public function resolveDestination(string $url): ResolvedDestination
    {
        $scheme = parse_url($url, PHP_URL_SCHEME);

        if (!is_string($scheme) || !in_array(strtolower($scheme), ['http', 'https'], true)) {
            throw new SsrfBlockedException('Invalid URL.');
        }

        $host = parse_url($url, PHP_URL_HOST);

        if (!is_string($host) || $host === '') {
            throw new SsrfBlockedException('Invalid URL.');
        }

        $host = $this->normalizeHost($host);

        if ($host === null || $host === '') {
            throw new SsrfBlockedException('Invalid URL.');
        }

        $port = parse_url($url, PHP_URL_PORT);

        if ($port !== null && !is_int($port)) {
            throw new SsrfBlockedException('Invalid URL.');
        }

        $port ??= strtolower($scheme) === 'https' ? 443 : 80;

        $canonicalIp = $this->canonicalIp($host);

        if ($canonicalIp !== null && $canonicalIp !== '') {
            if (!$this->isPublicIp($canonicalIp)) {
                throw new SsrfBlockedException('Invalid URL.');
            }

            // Encoded IPv4 forms are recognized by the policy but are not
            // inet_pton literals. Pass the canonical address as the host so
            // the production factory can derive the IP-literal flag from it.
            $literalHost = @inet_pton($host) === false ? $canonicalIp : $host;

            return ProductionDestinationFactory::create($literalHost, $port, [$canonicalIp], true);
        }

        $addresses = $this->publicAddressesForHostname($host);

        if ($addresses === null || $addresses === []) {
            throw new SsrfBlockedException('Invalid URL.');
        }

        return ProductionDestinationFactory::create($host, $port, $addresses, false);
    }

    /**
     * Normalize a host into a lower-case, bracket-free form.
     *
     * Returns null when the host is empty, overlong, contains a scope
     * zone, or carries control or non-ASCII characters that prevent safe
     * classification.
     *
     * @param string $host The raw host as returned by parse_url.
     *
     * @return string|null The normalized host, or null when unsafe.
     */
    private function normalizeHost(string $host): ?string
    {
        $host = strtolower(trim($host));

        if ($host === '' || strlen($host) > 253) {
            return null;
        }

        if (str_starts_with($host, '[') && str_ends_with($host, ']')) {
            $host = substr($host, 1, -1);

            if ($host === '') {
                return null;
            }
        }

        if (str_contains($host, '%') || preg_match('/[\x00-\x20\x7F]/', $host) === 1) {
            return null;
        }

        if (preg_match('/[^\x20-\x7E]/', $host) === 1) {
            return null;
        }

        return $host;
    }

    /**
     * Normalize a host into a canonical IP address.
     *
     * Accepts standard dotted IPv4, encoded IPv4 forms (single decimal
     * integer, hexadecimal, octal, and short dotted forms), IPv6 literals,
     * and IPv4-mapped IPv6. IPv4-compatible IPv6 is deliberately not folded;
     * its canonical IPv6 form is returned so the fixed validator rejects it.
     * Returns null when the host is not an IP address in any supported form.
     *
     * @param string $host The normalized host.
     *
     * @return string|null The canonical IP address, or null.
     */
    private function canonicalIp(string $host): ?string
    {
        if (str_contains($host, ':')) {
            $bytes = @inet_pton($host);

            if ($bytes === false || strlen($bytes) !== 16) {
                return null;
            }

            $mapped = substr($bytes, 0, 10) === "\0\0\0\0\0\0\0\0\0\0"
                && substr($bytes, 10, 2) === "\xff\xff";

            if ($mapped) {
                $v4 = inet_ntop(substr($bytes, 12, 4));

                return $v4 === false ? null : $v4;
            }

            $v6 = inet_ntop($bytes);

            return $v6 === false ? null : $v6;
        }

        return $this->canonicalIpv4($host);
    }

    /**
     * Normalize an IPv4 literal in any supported representation.
     *
     * Handles dotted decimal, short dotted forms (a.b, a.b.c), and
     * per-part decimal, hexadecimal (0x...), and octal (leading zero)
     * notation, including single-part integer forms such as 2130706433,
     * 0x7f000001, and 017700000001.
     *
     * @param string $host The normalized host.
     *
     * @return string|null The canonical dotted-quad address, or null.
     */
    private function canonicalIpv4(string $host): ?string
    {
        $parts = explode('.', $host);

        if (count($parts) > 4) {
            return null;
        }

        $num = 0;

        foreach ($parts as $index => $part) {
            $value = $this->ipv4PartValue($part);

            if ($value === null) {
                return null;
            }

            if ($index < count($parts) - 1) {
                if ($value > 255) {
                    return null;
                }

                $num = ($num << 8) | $value;
            } else {
                $bits = 8 * (4 - count($parts) + 1);
                $max = $bits === 32 ? 0xffffffff : (1 << $bits) - 1;

                if ($value > $max) {
                    return null;
                }

                $num = ($num << $bits) | $value;
            }

            if ($num > 0xffffffff) {
                return null;
            }
        }

        $ip = long2ip($num);

        return $ip === false ? null : $ip;
    }

    /**
     * Convert a single IPv4 part to its integer value.
     *
     * Supports decimal, hexadecimal (0x...), and octal (leading zero)
     * notation. Returns null when the part is not a valid numeric literal
     * or overflows a 32-bit value.
     *
     * @param string $part The part to convert.
     *
     * @return int|null The integer value, or null when invalid.
     */
    private function ipv4PartValue(string $part): ?int
    {
        if ($part === '' || preg_match('/^[0-9a-fA-FxX]+$/', $part) !== 1) {
            return null;
        }

        if (preg_match('/^0[xX][0-9a-fA-F]+$/', $part) === 1) {
            $value = hexdec(substr($part, 2));
        } elseif (preg_match('/^0[0-7]+$/', $part) === 1) {
            $value = octdec($part);
        } elseif (preg_match('/^[0-9]+$/', $part) === 1) {
            $value = intval($part);
        } else {
            return null;
        }

        if (!is_int($value) || $value < 0 || $value > 0xffffffff) {
            return null;
        }

        return $value;
    }

    /**
     * Return whether a canonical IP address is publicly routable.
     */
    private function isPublicIp(string $ip): bool
    {
        return PublicAddressValidator::instance()->isPublic($ip);
    }

    /**
     * Return the canonical public addresses for a hostname.
     *
     * The hostname must be a structurally valid DNS name that is not
     * localhost and that resolves exclusively to public addresses. Every
     * answer is canonicalized before validation; an empty result or any
     * unclassifiable address fails closed.
     *
     * @param string $host The normalized hostname.
     *
     * @return list<non-empty-string>|null The validated addresses, or null
     *                                     when unsafe.
     */
    private function publicAddressesForHostname(string $host): ?array
    {
        $lookupHost = rtrim($host, '.');

        if ($lookupHost === '') {
            return null;
        }

        if ($lookupHost === 'localhost' || str_ends_with($lookupHost, '.localhost')) {
            return null;
        }

        if (preg_match('/^[0-9.]+$/', $lookupHost) === 1) {
            return null;
        }

        $pattern = '/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)(?:\.(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?))*$/';

        if (preg_match($pattern, $lookupHost) !== 1) {
            return null;
        }

        $ips = $this->resolve($lookupHost);

        if ($ips === []) {
            return null;
        }

        $addresses = [];

        foreach ($ips as $ip) {
            $canonical = $this->canonicalIp($ip);

            if ($canonical === null || $canonical === '' || !$this->isPublicIp($canonical)) {
                return null;
            }

            $addresses[$canonical] = true;
        }

        return array_keys($addresses);
    }

    /**
     * Resolve a hostname to its IP addresses.
     *
     * The injected resolver is called every time; no answer is cached.
     *
     * @param string $host The hostname to resolve.
     *
     * @return list<string> The resolved IP addresses.
     */
    private function resolve(string $host): array
    {
        $ips = ($this->resolver)($host);

        $ips = is_array($ips) ? $ips : [];

        return array_values(array_filter(
            $ips,
            static fn (mixed $ip): bool => is_string($ip) && $ip !== '',
        ));
    }

    /**
     * Resolve a hostname using the system resolver.
     *
     * Collects every A and AAAA record; falls back to gethostbynamel when
     * dns_get_record produces nothing. An empty result indicates the name
     * could not be resolved and is treated as a failed-closed outcome by
     * the caller.
     *
     * @param string $host The hostname to resolve.
     *
     * @return list<string> The resolved IP addresses.
     */
    private function resolveDns(string $host): array
    {
        $ips = [];

        $records = @dns_get_record($host, DNS_A | DNS_AAAA);

        if (is_array($records)) {
            foreach ($records as $record) {
                $type = $record['type'] ?? '';

                if ($type === 'A' && isset($record['ip']) && is_string($record['ip'])) {
                    $ips[] = $record['ip'];
                }

                if ($type === 'AAAA' && isset($record['ipv6']) && is_string($record['ipv6'])) {
                    $ips[] = $record['ipv6'];
                }
            }
        }

        if ($ips === []) {
            $lookup = @gethostbynamel($host);

            if (is_array($lookup)) {
                foreach ($lookup as $ip) {
                    $ips[] = $ip;
                }
            }
        }

        return array_values(array_unique($ips));
    }
}
