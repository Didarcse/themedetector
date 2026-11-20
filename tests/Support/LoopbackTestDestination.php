<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Modules\Http\ResolvedDestination;

/**
 * Test-only convenience wrapper for local fixture-server destinations.
 *
 * It never uses the production destination factory: loopback metadata is
 * created by LoopbackDestinationFactory under tests/Support.
 */
final class LoopbackTestDestination
{
    public static function forUrl(string $url): ResolvedDestination
    {
        return LoopbackDestinationFactory::forUrl(
            $url,
            static fn (string $host): array => match ($host) {
                '127.0.0.1', 'localhost' => ['127.0.0.1'],
                default => [],
            },
        );
    }
}
