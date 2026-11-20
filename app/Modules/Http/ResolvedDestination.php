<?php

declare(strict_types=1);

namespace App\Modules\Http;

use InvalidArgumentException;

/**
 * Immutable, validated destination metadata for a single HTTP request.
 *
 * Instances are created through ProductionDestinationFactory, which always
 * uses PublicAddressValidator. There is deliberately no public API that
 * accepts an arbitrary AddressValidator.
 *
 * PHP has no package-private visibility, so the production creation method is
 * public only so the production factory can call it. It hardcodes the fixed
 * validator and does not expose injection. A same-process caller can still use
 * reflection to bypass visibility; tests/Support/LoopbackDestinationFactory
 * does exactly that for local fixtures and is never loaded in production.
 */
final readonly class ResolvedDestination
{
    /**
     * @param non-empty-string $host
     * @param int $port
     * @param non-empty-list<non-empty-string> $addresses
     * @param bool $ipLiteral
     */
    private function __construct(
        private string $host,
        private int $port,
        private array $addresses,
        private bool $ipLiteral,
    ) {
    }

    /**
     * Create a destination after applying the fixed production validator.
     *
     * The $ipLiteral argument is kept for API compatibility but is never
     * trusted as the source of truth: it must agree with the host, and the
     * stored flag is derived from the host itself.
     *
     * @internal Called only by ProductionDestinationFactory. Tests that need
     *           loopback addresses use the reflection-based factory under
     *           tests/Support instead.
     *
     * @param string       $host
     * @param int          $port
     * @param array<mixed> $addresses
     * @param bool         $ipLiteral
     *
     * @throws InvalidArgumentException When the supplied metadata is not a
     *                                  usable public destination.
     */
    public static function fromProductionPolicy(
        string $host,
        int $port,
        array $addresses,
        bool $ipLiteral,
    ): self {
        $host = self::assertHost($host);

        $hostBytes = @inet_pton($host);
        $derivedIpLiteral = $hostBytes !== false;

        if ($ipLiteral !== $derivedIpLiteral) {
            throw new InvalidArgumentException('IP-literal flag does not match host.');
        }

        if ($port < 1 || $port > 65535 || $addresses === []) {
            throw new InvalidArgumentException('Invalid validated destination.');
        }

        $validator = PublicAddressValidator::instance();
        $validated = [];

        foreach ($addresses as $address) {
            if (!is_string($address) || $address === '') {
                throw new InvalidArgumentException('Invalid validated destination address.');
            }

            $bytes = @inet_pton($address);

            if ($bytes === false) {
                throw new InvalidArgumentException('Invalid validated destination address.');
            }

            $canonical = @inet_ntop(self::canonicalAddressBytes($bytes));

            if ($canonical === false || $canonical === '') {
                throw new InvalidArgumentException('Invalid validated destination address.');
            }

            if (!$validator->isPublic($canonical)) {
                throw new InvalidArgumentException('Destination address is not permitted.');
            }

            $validated[$canonical] = true;
        }

        if ($hostBytes !== false) {
            $hostAddress = @inet_ntop(self::canonicalAddressBytes($hostBytes));

            if ($hostAddress === false || !isset($validated[$hostAddress])) {
                throw new InvalidArgumentException('IP-literal host address is not in the validated address set.');
            }
        }

        return new self($host, $port, array_keys($validated), $derivedIpLiteral);
    }

    /**
     * Fold IPv4-mapped IPv6 addresses to dotted quad.
     *
     * IPv4-compatible IPv6 is deliberately left in IPv6 form so the fixed
     * validator rejects it as outside 2000::/3 instead of disguising it as
     * an IPv4 address.
     */
    private static function canonicalAddressBytes(string $bytes): string
    {
        if (strlen($bytes) !== 16) {
            return $bytes;
        }

        $mapped = substr($bytes, 0, 10) === str_repeat("\0", 10)
            && substr($bytes, 10, 2) === "\xff\xff";

        return $mapped ? substr($bytes, 12, 4) : $bytes;
    }

    /**
     * Reject hosts that cannot be safely used in a URL or CURLOPT_RESOLVE.
     *
     * @return non-empty-string The validated host.
     */
    private static function assertHost(string $host): string
    {
        if ($host === '' || strlen($host) > 253) {
            throw new InvalidArgumentException('Invalid validated destination.');
        }

        if (preg_match('/^[a-z0-9.\-:]+$/', $host) !== 1) {
            throw new InvalidArgumentException('Invalid validated destination host.');
        }

        return $host;
    }

    /**
     * Return the normalized destination hostname or IP literal.
     */
    public function host(): string
    {
        return $this->host;
    }

    /**
     * Return the destination TCP port.
     */
    public function port(): int
    {
        return $this->port;
    }

    /**
     * Return the canonical addresses validated by the destination policy.
     *
     * @return non-empty-list<non-empty-string>
     */
    public function addresses(): array
    {
        return $this->addresses;
    }

    /**
     * Return whether the URL host was an IP literal.
     */
    public function isIpLiteral(): bool
    {
        return $this->ipLiteral;
    }
}
