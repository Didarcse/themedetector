<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Modules\Http\Curl\CurlAdapterInterface;
use App\Modules\Http\Curl\CurlPinning;
use App\Modules\Http\Curl\CurlResponse;
use App\Modules\Http\ResolvedDestination;

/**
 * Test-only cURL adapter for same-hostname redirect pinning tests.
 *
 * The destination supplied by CurlHttpClient is recorded untouched, including
 * the CURLOPT_RESOLVE value the production adapter would build from it. Only
 * the network leg is remapped to the local fixture through the existing
 * LoopbackCurlAdapter. Production transports are never modified and still
 * reject the loopback destinations used by this adapter.
 */
final class RecordingLoopbackCurlAdapter implements CurlAdapterInterface
{
    /** @var list<string> */
    private array $urls = [];

    /** @var list<ResolvedDestination> */
    private array $destinations = [];

    /** @var list<list<string>> */
    private array $resolveEntries = [];

    public function __construct(
        private readonly LoopbackCurlAdapter $adapter = new LoopbackCurlAdapter(),
    ) {
    }

    public function execute(
        string $url,
        int $timeout,
        string $userAgent,
        ResolvedDestination $destination,
    ): CurlResponse {
        $this->urls[] = $url;
        $this->destinations[] = $destination;
        $this->resolveEntries[] = $destination->isIpLiteral()
            ? []
            : [CurlPinning::resolveEntry($destination)];

        $fixtureDestination = LoopbackDestinationFactory::create(
            $destination->host(),
            $destination->port(),
            ['127.0.0.1'],
        );

        return $this->adapter->execute($url, $timeout, $userAgent, $fixtureDestination);
    }

    /**
     * @return list<string>
     */
    public function urls(): array
    {
        return $this->urls;
    }

    /**
     * @return list<ResolvedDestination>
     */
    public function destinations(): array
    {
        return $this->destinations;
    }

    /**
     * @return list<list<string>>
     */
    public function resolveEntries(): array
    {
        return $this->resolveEntries;
    }
}
