<?php

declare(strict_types=1);

namespace Tests\Support;

use CurlHandle;
use RuntimeException;

/**
 * Test-only cURL I/O stub for the legacy HttpClient unit tests.
 *
 * The production classes in App\Modules\Http call unqualified curl_*()
 * functions. PHP resolves those to same-named functions in the calling
 * namespace before falling back to the global extension functions, so the
 * companion legacy-curl-functions.php file can supply deterministic I/O
 * results. Production files are not modified, CurlFactory::create() still
 * runs with the fixed production validator, and HttpClient::verifyPeer()
 * still compares the reported peer with the pinned destination.
 *
 * @phpstan-type Exchange array{statusCode: int, rawHeaders: string, body: string, ip: string, port: int, url: string}
 * @phpstan-type HandleState array{options: array<int, mixed>, url: string, exchange: Exchange|null}
 */
final class LegacyCurlStub
{
    private static ?self $instance = null;

    /** @var list<Exchange> */
    private array $exchanges = [];

    private int $nextExchange = 0;

    private bool $active = false;

    /** @var array<int, HandleState> */
    private array $handles = [];

    public static function instance(): self
    {
        return self::$instance ??= new self();
    }

    /**
     * @param list<Exchange> $exchanges
     */
    public function script(array $exchanges): void
    {
        $this->exchanges = $exchanges;
        $this->nextExchange = 0;
        $this->active = true;
        $this->handles = [];
    }

    public function reset(): void
    {
        $this->exchanges = [];
        $this->nextExchange = 0;
        $this->active = false;
        $this->handles = [];
    }

    public function active(): bool
    {
        return $this->active;
    }

    public function init(): CurlHandle
    {
        $handle = \curl_init();

        if ($handle === false) {
            throw new RuntimeException('Failed to initialize a real cURL handle for the test stub.');
        }

        $this->handles[spl_object_id($handle)] = $this->emptyHandle();

        return $handle;
    }

    /**
     * @param array<int, mixed> $options
     */
    public function setoptArray(CurlHandle $handle, array $options): bool
    {
        $entry = $this->entry($handle);

        foreach ($options as $option => $value) {
            $entry['options'][$option] = $value;
        }

        $this->handles[spl_object_id($handle)] = $entry;

        return \curl_setopt_array($handle, $options);
    }

    public function setopt(CurlHandle $handle, int $option, mixed $value): bool
    {
        $entry = $this->entry($handle);
        $entry['options'][$option] = $value;

        if ($option === CURLOPT_URL && is_string($value)) {
            $entry['url'] = $value;
        }

        $this->handles[spl_object_id($handle)] = $entry;

        return \curl_setopt($handle, $option, $value);
    }

    public function execute(CurlHandle $handle): bool
    {
        if (!isset($this->exchanges[$this->nextExchange])) {
            throw new RuntimeException('No scripted cURL exchange is available.');
        }

        $exchange = $this->exchanges[$this->nextExchange++];
        $id = spl_object_id($handle);
        $entry = $this->entry($handle);
        $entry['exchange'] = $exchange;
        $this->handles[$id] = $entry;

        $headerCallback = $entry['options'][CURLOPT_HEADERFUNCTION] ?? null;

        if (is_callable($headerCallback)) {
            $lines = explode("\r\n", $exchange['rawHeaders']);
            $last = array_key_last($lines);

            foreach ($lines as $index => $line) {
                if ($index === $last && $line === '') {
                    continue;
                }

                $headerCallback($handle, $line . "\r\n");
            }
        }

        $writeCallback = $entry['options'][CURLOPT_WRITEFUNCTION] ?? null;

        if (is_callable($writeCallback) && $exchange['body'] !== '') {
            $writeCallback($handle, $exchange['body']);
        }

        return true;
    }

    public function getinfo(CurlHandle $handle, int $option): int|string|false|null
    {
        $exchange = $this->handles[spl_object_id($handle)]['exchange'] ?? null;

        if ($exchange !== null) {
            return match ($option) {
                CURLINFO_RESPONSE_CODE => $exchange['statusCode'],
                CURLINFO_PRIMARY_IP => $exchange['ip'],
                CURLINFO_PRIMARY_PORT => $exchange['port'],
                CURLINFO_EFFECTIVE_URL => $exchange['url'],
                default => null,
            };
        }

        $value = \curl_getinfo($handle, $option);

        return is_array($value) ? null : $value;
    }

    public function close(CurlHandle $handle): void
    {
        \curl_close($handle);
    }

    /**
     * @return array{resolveEntries: list<list<string>>, urls: list<string>, exchanges: int}
     */
    public function snapshot(): array
    {
        $resolveEntries = [];
        $urls = [];

        foreach ($this->handles as $handle) {
            $resolve = $handle['options'][CURLOPT_RESOLVE] ?? [];
            $entries = [];

            if (is_array($resolve)) {
                foreach ($resolve as $entry) {
                    if (is_string($entry)) {
                        $entries[] = $entry;
                    }
                }
            }

            $resolveEntries[] = $entries;
            $urls[] = $handle['url'];
        }

        return [
            'resolveEntries' => $resolveEntries,
            'urls' => $urls,
            'exchanges' => $this->nextExchange,
        ];
    }

    /**
     * @return HandleState
     */
    private function entry(CurlHandle $handle): array
    {
        $id = spl_object_id($handle);

        return $this->handles[$id] ?? $this->emptyHandle();
    }

    /**
     * @return HandleState
     */
    private function emptyHandle(): array
    {
        return ['options' => [], 'url' => '', 'exchange' => null];
    }
}
