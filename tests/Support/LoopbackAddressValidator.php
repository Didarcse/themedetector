<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Modules\Http\AddressValidator;
use App\Modules\Http\PublicAddressValidator;

/**
 * Test-only address validator that additionally accepts loopback addresses.
 *
 * Production code must never use this class: it exists solely so integration
 * tests can talk to a local fixture server through the real DNS-pinning
 * transport. Every non-loopback address keeps the production classification.
 */
final class LoopbackAddressValidator implements AddressValidator
{
    public function isPublic(string $ip): bool
    {
        $bytes = @inet_pton($ip);

        if ($bytes === false) {
            return false;
        }

        if (strlen($bytes) === 4) {
            return $bytes[0] === "\x7f" || PublicAddressValidator::instance()->isPublic($ip);
        }

        if (strlen($bytes) === 16) {
            return $ip === '::1' || PublicAddressValidator::instance()->isPublic($ip);
        }

        return false;
    }
}
