<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Modules\Http\ResolvedDestination;
use ReflectionClass;

/**
 * Test-only factory for destinations containing loopback addresses.
 *
 * Production has no API for this. The reflection below is used solely so
 * integration tests can drive the real cURL pinning path against a local
 * fixture server. PHP visibility is not an absolute in-process security
 * boundary; the point of this class is to keep the only loopback construction
 * path outside production code and autoload-dev.
 */
final class LoopbackDestinationFactory
{
    /**
     * @param non-empty-list<string> $addresses
     */
    public static function create(
        string $host,
        int $port,
        array $addresses,
        bool $ipLiteral = false,
    ): ResolvedDestination {
        $reflection = new ReflectionClass(ResolvedDestination::class);
        $destination = $reflection->newInstanceWithoutConstructor();

        $values = [
            'host' => $host,
            'port' => $port,
            'addresses' => array_values(array_unique($addresses)),
            'ipLiteral' => $ipLiteral,
        ];

        foreach ($values as $name => $value) {
            $property = $reflection->getProperty($name);
            $property->setValue($destination, $value);
        }

        return $destination;
    }

    /**
     * Build a loopback destination from a URL with a test resolver callback.
     *
     * @param callable(string): array<mixed> $resolver
     */
    public static function forUrl(
        string $url,
        callable $resolver,
        ?int $port = null,
    ): ResolvedDestination {
        $parts = parse_url($url);
        $host = is_array($parts) && isset($parts['host'])
            ? strtolower(trim($parts['host'], '[]'))
            : '';

        if ($host === '') {
            throw new \InvalidArgumentException('Invalid test URL.');
        }

        $addresses = array_values(array_filter(
            $resolver($host),
            static fn (mixed $ip): bool => is_string($ip) && $ip !== '',
        ));

        if ($addresses === []) {
            throw new \InvalidArgumentException('Test resolver returned no addresses.');
        }

        return self::create(
            $host,
            $port ?? (is_array($parts) && isset($parts['port'])
                ? $parts['port']
                : 80),
            $addresses,
            false,
        );
    }
}
