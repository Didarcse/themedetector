<?php

declare(strict_types=1);

namespace Tests\Unit\ThemeExtraction\Shopify;

use App\Modules\Detection\DetectionContext;
use App\Modules\ThemeExtraction\Shopify\ShopifyThemeExtractor;
use App\Modules\ThemeExtraction\Shopify\ShopifyThemeLocator;
use App\Modules\ThemeExtraction\Shopify\ShopifyThemeMetadataMapper;
use App\Modules\ThemeExtraction\Shopify\ShopifyThemeParser;
use App\Modules\ThemeExtraction\ThemeExtractionResult;
use PHPUnit\Framework\TestCase;

/**
 * Security regression tests for the ShopifyThemeExtractor pipeline.
 *
 * These tests verify that rejected or truncated Shopify object bodies never
 * surface as a successful theme extraction. The real locator, parser, and
 * mapper are used; no HTTP is performed.
 */
final class ShopifyThemeExtractorSecurityTest extends TestCase
{
    /**
     * Verify that a rejected deep object does not produce partial success.
     */
    public function test_extract_returns_failed_result_when_depth_limit_is_exceeded(): void
    {
        $branch = $this->nestedObject(ShopifyThemeParser::MAX_DEPTH);
        $object = '{ theme: { name: "Dawn" }, hostile: ' . $branch . ' }';

        $result = $this->extract($this->page($object));

        self::assertFalse($result->isExtracted());
        self::assertNull($result->theme());
        self::assertSame(0, $result->confidence());
    }

    /**
     * Verify that an oversized object carrying valid theme data is rejected.
     */
    public function test_extract_returns_failed_result_when_byte_limit_is_exceeded(): void
    {
        $object = '{ theme: { name: "Dawn" }, junk: "'
            . str_repeat('a', ShopifyThemeParser::MAX_INPUT_BYTES)
            . '" }';

        $result = $this->extract($this->page($object));

        self::assertFalse($result->isExtracted());
        self::assertNull($result->theme());
        self::assertSame(0, $result->confidence());
    }

    /**
     * Verify that a truncated Shopify object does not produce a theme result.
     */
    public function test_extract_returns_failed_result_for_truncated_object(): void
    {
        $html = '<html><body>'
            . '<script>window.Shopify = { theme: { name: "Dawn" };</script>'
            . '</body></html>';

        $result = $this->extract($html);

        self::assertFalse($result->isExtracted());
        self::assertNull($result->theme());
        self::assertSame(0, $result->confidence());
    }

    /**
     * Run the real extraction pipeline against the given HTML.
     */
    private function extract(string $html): ThemeExtractionResult
    {
        $extractor = new ShopifyThemeExtractor(
            new ShopifyThemeLocator(),
            new ShopifyThemeParser(),
            new ShopifyThemeMetadataMapper(),
        );

        $context = new DetectionContext(
            originalUrl: 'https://example.com',
            finalUrl: 'https://example.com',
            html: $html,
            statusCode: 200,
        );

        return $extractor->extract($context);
    }

    /**
     * Wrap an object body in a minimal Shopify storefront page.
     */
    private function page(string $objectBody): string
    {
        return '<html><body><script>window.Shopify = ' . $objectBody . ';</script></body></html>';
    }

    /**
     * Build a chain containing the requested number of nested objects.
     */
    private function nestedObject(int $objects): string
    {
        $text = '{ value: 1 }';

        for ($i = 1; $i < $objects; $i++) {
            $text = '{ junk: ' . $text . ' }';
        }

        return $text;
    }
}
