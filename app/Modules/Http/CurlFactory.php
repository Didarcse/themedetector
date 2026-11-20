<?php

declare(strict_types=1);

namespace App\Modules\Http;

use App\Modules\Http\Curl\CurlPinning;

/**
 * Factory for creating pre-configured cURL handles.
 *
 * Centralises default cURL options so every request shares a consistent
 * transport configuration. Used by HttpClient.
 */
final class CurlFactory
{
    private function __construct()
    {
    }

    /**
     * Create and return a fully configured, DNS-pinned cURL handle.
     *
     * The destination is independently re-validated with the fixed production
     * validator before any handle is created. There is no validator parameter
     * and no configuration hook.
     *
     * Existing transport settings are unchanged. The validated address set
     * is added through CURLOPT_RESOLVE for hostname destinations, and
     * environment proxies are disabled so the peer check cannot see a
     * proxy instead of the pinned host.
     */
    public static function create(ResolvedDestination $destination): \CurlHandle
    {
        CurlPinning::assertSupported();
        CurlPinning::assertPublicAddresses($destination);

        $handle = curl_init();

        if ($handle === false) {
            throw new HttpException('Failed to initialize cURL.');
        }

        $options = [
            CURLOPT_RETURNTRANSFER  => true,
            CURLOPT_FOLLOWLOCATION  => false,
            CURLOPT_FRESH_CONNECT   => true,
            CURLOPT_FORBID_REUSE    => true,
            CURLOPT_MAXREDIRS       => 10,
            CURLOPT_CONNECTTIMEOUT  => 10,
            CURLOPT_TIMEOUT         => 30,
            CURLOPT_ENCODING        => '',
            CURLOPT_HTTP_VERSION    => CURL_HTTP_VERSION_2TLS,
            CURLOPT_SSL_VERIFYPEER  => true,
            CURLOPT_SSL_VERIFYHOST  => 2,
            CURLOPT_PROTOCOLS       => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_USERAGENT       => UserAgent::random(),
            CURLOPT_HEADER          => true,
            CURLOPT_FAILONERROR     => false,
            CURLOPT_IPRESOLVE       => CURL_IPRESOLVE_WHATEVER,
            CURLOPT_PROXY           => '',
            CURLOPT_NOPROXY         => '*',
        ];

        if (!$destination->isIpLiteral()) {
            $options[CURLOPT_RESOLVE] = [CurlPinning::resolveEntry($destination)];
        }

        if (curl_setopt_array($handle, $options) === false) {
            curl_close($handle);

            throw new HttpException('Failed to configure cURL options.');
        }

        return $handle;
    }
}
