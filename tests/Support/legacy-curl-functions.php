<?php

declare(strict_types=1);

namespace App\Modules\Http;

use CurlHandle;
use Tests\Support\LegacyCurlStub;

/**
 * Test-only native cURL stand-ins for the App\Modules\Http namespace.
 *
 * These functions are loaded only by the legacy HttpClient redirect test.
 * When no script is active they delegate to the real extension functions, so
 * no other test observes changed behavior. When a script is active they supply
 * deterministic I/O results while the real CurlFactory validation and peer
 * verification still execute.
 */

function curl_init(?string $url = null): CurlHandle|false
{
    if (LegacyCurlStub::instance()->active()) {
        return LegacyCurlStub::instance()->init();
    }

    return $url === null ? \curl_init() : \curl_init($url);
}

/**
 * @param array<int, mixed> $options
 */
function curl_setopt_array(CurlHandle $handle, array $options): bool
{
    if (LegacyCurlStub::instance()->active()) {
        return LegacyCurlStub::instance()->setoptArray($handle, $options);
    }

    return \curl_setopt_array($handle, $options);
}

function curl_setopt(CurlHandle $handle, int $option, mixed $value): bool
{
    if (LegacyCurlStub::instance()->active()) {
        return LegacyCurlStub::instance()->setopt($handle, $option, $value);
    }

    return \curl_setopt($handle, $option, $value);
}

function curl_exec(CurlHandle $handle): bool|string
{
    if (LegacyCurlStub::instance()->active()) {
        return LegacyCurlStub::instance()->execute($handle);
    }

    return \curl_exec($handle);
}

function curl_getinfo(CurlHandle $handle, int $option): int|string|false|null
{
    if (LegacyCurlStub::instance()->active()) {
        return LegacyCurlStub::instance()->getinfo($handle, $option);
    }

    $value = \curl_getinfo($handle, $option);

    return is_array($value) ? null : $value;
}

function curl_close(CurlHandle $handle): void
{
    if (LegacyCurlStub::instance()->active()) {
        LegacyCurlStub::instance()->close($handle);

        return;
    }

    \curl_close($handle);
}

function curl_error(CurlHandle $handle): string
{
    return \curl_error($handle);
}

function curl_errno(CurlHandle $handle): int
{
    return \curl_errno($handle);
}
