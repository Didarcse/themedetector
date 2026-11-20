<?php

declare(strict_types=1);

namespace App\Modules\Http;

/**
 * Validates whether an IP address is publicly routable.
 */
interface AddressValidator
{
    /**
     * Return whether the supplied IP address is publicly routable.
     */
    public function isPublic(string $ip): bool;
}
