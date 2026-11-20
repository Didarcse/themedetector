<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Modules\Http\BoundedBodyCollector;
use App\Modules\Http\BoundedHeaderCollector;
use App\Modules\Http\Curl\CurlAdapterInterface;
use App\Modules\Http\Curl\CurlPinning;
use App\Modules\Http\Curl\CurlResponse;
use App\Modules\Http\Exceptions\HttpClientException;
use App\Modules\Http\ResolvedDestination;
use CurlHandle;

/**
 * Test-only cURL adapter for local fixture-server integration tests.
 *
 * It mirrors NativeCurlAdapter's pinning, proxy, fresh-connection, peer and
 * bounded-collector behavior, but applies LoopbackAddressValidator so tests
 * can reach a local server. Production transports never reference this class.
 */
final readonly class LoopbackCurlAdapter implements CurlAdapterInterface
{
    public function __construct(
        private int $maxResponseBytes = BoundedBodyCollector::DEFAULT_MAX_BYTES,
        private int $maxHeaderBytes = BoundedHeaderCollector::DEFAULT_MAX_BYTES,
    ) {
    }

    public function execute(
        string $url,
        int $timeout,
        string $userAgent,
        ResolvedDestination $destination,
    ): CurlResponse {
        if (filter_var($url, FILTER_VALIDATE_URL) === false) {
            throw new HttpClientException('Invalid URL.');
        }

        CurlPinning::assertSupported();
        $this->assertLoopbackAddresses($destination);

        $handle = curl_init();

        if ($handle === false) {
            throw new HttpClientException('Failed to initialize cURL.');
        }

        $collector = new BoundedBodyCollector($this->maxResponseBytes);
        $headerCollector = new BoundedHeaderCollector($this->maxHeaderBytes);

        try {
            $options = [
                CURLOPT_URL             => $url,
                CURLOPT_RETURNTRANSFER  => false,
                CURLOPT_HEADER          => false,
                CURLOPT_HEADERFUNCTION  => static fn (CurlHandle $h, string $line): int =>
                    $headerCollector->write($line),
                CURLOPT_WRITEFUNCTION   => static fn (CurlHandle $h, string $chunk): int =>
                    $collector->write($chunk),
                CURLOPT_FOLLOWLOCATION  => false,
                CURLOPT_FRESH_CONNECT   => true,
                CURLOPT_FORBID_REUSE    => true,
                CURLOPT_MAXREDIRS       => 10,
                CURLOPT_TIMEOUT         => $timeout,
                CURLOPT_CONNECTTIMEOUT  => 5,
                CURLOPT_USERAGENT       => $userAgent,
                CURLOPT_HTTPGET         => true,
                CURLOPT_HTTP_VERSION    => CURL_HTTP_VERSION_1_1,
                CURLOPT_SSL_VERIFYPEER  => true,
                CURLOPT_SSL_VERIFYHOST  => 2,
                CURLOPT_PROTOCOLS       => CURLPROTO_HTTP | CURLPROTO_HTTPS,
                CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
                CURLOPT_ENCODING        => '',
                CURLOPT_PROXY           => '',
                CURLOPT_NOPROXY         => '*',
            ];

            if (!$destination->isIpLiteral()) {
                $options[CURLOPT_RESOLVE] = [CurlPinning::resolveEntry($destination)];
            }

            if (curl_setopt_array($handle, $options) === false) {
                throw new HttpClientException('Failed to configure cURL options.');
            }

            if (curl_exec($handle) === false) {
                if ($collector->exceeded()) {
                    throw new HttpClientException('Response body exceeds the maximum allowed size.');
                }

                if ($headerCollector->exceeded()) {
                    throw new HttpClientException('Response headers exceed the maximum allowed size.');
                }

                $error = curl_error($handle);

                if ($error === '') {
                    $error = 'Unknown cURL error (errno ' . curl_errno($handle) . ').';
                }

                throw new HttpClientException('cURL error: ' . $error);
            }

            $ip = curl_getinfo($handle, CURLINFO_PRIMARY_IP);
            $port = curl_getinfo($handle, CURLINFO_PRIMARY_PORT);

            if (!CurlPinning::matchesPeer($destination, $ip, $port)) {
                throw new HttpClientException('Connected peer verification failed.');
            }

            return new CurlResponse(
                originalUrl: $url,
                finalUrl: (string) curl_getinfo($handle, CURLINFO_EFFECTIVE_URL),
                statusCode: (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE),
                rawHeaders: $headerCollector->headers(),
                body: $collector->body(),
            );
        } finally {
            curl_close($handle);
        }
    }

    private function assertLoopbackAddresses(ResolvedDestination $destination): void
    {
        $validator = new LoopbackAddressValidator();

        foreach ($destination->addresses() as $address) {
            $canonical = CurlPinning::canonicalize($address);

            if ($canonical === null || !$validator->isPublic($canonical)) {
                throw new HttpClientException('Destination address is not permitted.');
            }
        }
    }
}
