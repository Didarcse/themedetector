<?php

declare(strict_types=1);

namespace App\Modules\Http;

use InvalidArgumentException;

/**
 * Production-only factory for validated, pinnable destinations.
 *
 * This factory deliberately has no validator parameter and no configuration
 * hook. It always applies PublicAddressValidator::instance() through
 * ResolvedDestination's production constructor. Loopback-capable validators
 * exist only in tests/Support and are never reachable from this API.
 *
 * PHP visibility is not an absolute in-process security boundary: reflection
 * can still bypass private constructors. The guarantee here is architectural —
 * production APIs have no injection path — not a process-level sandbox against
 * deliberately malicious in-process code.
 */
final class ProductionDestinationFactory
{
    private function __construct()
    {
    }

    /**
     * Create a destination whose addresses passed the fixed production policy.
     *
     * The $ipLiteral argument must agree with the host; the stored flag is
     * derived from the host and cannot be forged by the caller.
     *
     * @param string       $host
     * @param int          $port
     * @param array<mixed> $addresses
     * @param bool         $ipLiteral
     *
     * @throws InvalidArgumentException When the destination is unsafe or
     *                                  malformed.
     */
    public static function create(
        string $host,
        int $port,
        array $addresses,
        bool $ipLiteral,
    ): ResolvedDestination {
        return ResolvedDestination::fromProductionPolicy($host, $port, $addresses, $ipLiteral);
    }
}
