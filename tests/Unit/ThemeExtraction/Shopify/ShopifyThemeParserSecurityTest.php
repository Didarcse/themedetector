<?php

declare(strict_types=1);

namespace Tests\Unit\ThemeExtraction\Shopify;

use App\Modules\ThemeExtraction\Shopify\ShopifyThemeParser;
use PHPUnit\Framework\TestCase;

/**
 * Security regression tests for the bounded Shopify theme parser.
 *
 * TD-DOS-01 was caused by recursive object parsing: every nested object
 * called back into the property parser through PHP's call stack. These tests
 * pin the explicit safety limits, verify that legitimate data and boundary
 * values still work, and prove that hostile depth, node-count, byte-size,
 * and malformed inputs fail closed without a partial detection result.
 */
final class ShopifyThemeParserSecurityTest extends TestCase
{
    /**
     * Verify that the documented limits are explicit and stable.
     */
    public function test_security_limits_are_explicit(): void
    {
        self::assertSame(32, ShopifyThemeParser::MAX_DEPTH);
        self::assertSame(1024, ShopifyThemeParser::MAX_PROPERTIES);
        self::assertSame(262144, ShopifyThemeParser::MAX_INPUT_BYTES);
    }

    /**
     * Verify that legitimate Shopify metadata remains supported.
     */
    public function test_parse_accepts_valid_shopify_metadata(): void
    {
        $raw = $this->parser()->parse('{ theme: { id: 8, name: "Dawn", role: "main" } }');

        self::assertNotNull($raw);
        self::assertSame('Dawn', $raw->name());
        self::assertSame(8, $raw->id());
        self::assertSame('main', $raw->role());
    }

    /**
     * Verify that nesting one level below the maximum is accepted.
     */
    public function test_parse_accepts_nesting_just_below_max_depth(): void
    {
        $object = $this->objectWithNestedBranch(ShopifyThemeParser::MAX_DEPTH - 2);

        $raw = $this->parser()->parse($object);

        self::assertNotNull($raw);
        self::assertSame('Dawn', $raw->name());
    }

    /**
     * Verify that nesting exactly at the maximum depth is accepted.
     */
    public function test_parse_accepts_nesting_at_max_depth(): void
    {
        $object = $this->objectWithNestedBranch(ShopifyThemeParser::MAX_DEPTH - 1);

        $raw = $this->parser()->parse($object);

        self::assertNotNull($raw);
        self::assertSame('Dawn', $raw->name());
    }

    /**
     * Verify that nesting one level beyond the maximum fails the whole parse.
     */
    public function test_parse_rejects_nesting_above_max_depth(): void
    {
        $object = $this->objectWithNestedBranch(ShopifyThemeParser::MAX_DEPTH);

        self::assertNull($this->parser()->parse($object));
    }

    /**
     * Verify that a hostile branch after a valid theme cannot be bypassed by
     * an early return or by reporting partial success.
     */
    public function test_parse_rejects_deep_branch_after_valid_theme(): void
    {
        $branch = $this->nestedObject(ShopifyThemeParser::MAX_DEPTH);
        $object = '{ theme: { name: "Dawn" }, hostile: ' . $branch . ' }';

        self::assertNull($this->parser()->parse($object));
    }

    /**
     * Verify that an over-depth object hidden in a duplicate property rejects
     * the entire parse.
     */
    public function test_parse_rejects_over_depth_object_in_duplicate_property(): void
    {
        $object = '{ theme: { name: "Dawn" }, theme: { nested: '
            . $this->nestedObject(ShopifyThemeParser::MAX_DEPTH)
            . ' } }';

        self::assertNull($this->parser()->parse($object));
    }

    /**
     * Verify that a shallow duplicate object is still validated without
     * replacing the first value.
     */
    public function test_parse_preserves_first_value_when_duplicate_object_is_shallow(): void
    {
        $object = '{ theme: { id: 8, name: "Dawn", role: "main" }, '
            . 'theme: { id: 9, name: "Hostile", role: "other", nested: { name: "child" } } }';

        $raw = $this->parser()->parse($object);

        self::assertNotNull($raw);
        self::assertSame('Dawn', $raw->name());
        self::assertSame(8, $raw->id());
        self::assertSame('main', $raw->role());
    }

    /**
     * Verify that a duplicate object subtree counts toward the global property
     * limit.
     */
    public function test_parse_rejects_duplicate_object_exceeding_property_limit(): void
    {
        $object = '{ theme: { name: "Dawn" }, theme: { nested: '
            . $this->objectWithProperties(ShopifyThemeParser::MAX_PROPERTIES)
            . ' } }';

        self::assertNull($this->parser()->parse($object));
    }

    /**
     * Verify that duplicate properties nested inside a duplicate object are
     * validated too.
     */
    public function test_parse_rejects_over_depth_object_in_nested_duplicate_property(): void
    {
        $object = '{ theme: { name: "Dawn" }, theme: { nested: { name: "first" }, nested: '
            . $this->nestedObject(ShopifyThemeParser::MAX_DEPTH)
            . ' } }';

        self::assertNull($this->parser()->parse($object));
    }

    /**
     * Verify that an object inside an array at the maximum allowed depth is
     * still accepted.
     */
    public function test_parse_accepts_array_object_at_max_depth(): void
    {
        $object = '{ theme: { name: "Dawn" }, data: '
            . $this->arrayWithNestedObject(ShopifyThemeParser::MAX_DEPTH - 1)
            . ' }';

        $raw = $this->parser()->parse($object);

        self::assertNotNull($raw);
        self::assertSame('Dawn', $raw->name());
    }

    /**
     * Verify that an object one level above the limit inside an array rejects
     * the entire parse.
     */
    public function test_parse_rejects_array_object_above_max_depth(): void
    {
        $object = '{ theme: { name: "Dawn" }, data: '
            . $this->arrayWithNestedObject(ShopifyThemeParser::MAX_DEPTH)
            . ' }';

        self::assertNull($this->parser()->parse($object));
    }

    /**
     * Verify that nested arrays cannot hide objects above the depth limit.
     */
    public function test_parse_rejects_deep_objects_inside_multiple_nested_arrays(): void
    {
        $object = '{ theme: { name: "Dawn" }, data: '
            . $this->arrayWithNestedObject(ShopifyThemeParser::MAX_DEPTH, 3)
            . ' }';

        self::assertNull($this->parser()->parse($object));
    }

    /**
     * Verify that an array branch after a valid theme cannot bypass the depth
     * limit or report partial success.
     */
    public function test_parse_rejects_hostile_array_branch_after_valid_theme(): void
    {
        $object = '{ theme: { name: "Dawn" }, data: '
            . $this->arrayWithNestedObject(ShopifyThemeParser::MAX_DEPTH)
            . ' }';

        self::assertNull($this->parser()->parse($object));
    }

    /**
     * Verify that arrays with objects within the limit keep their existing
     * unsupported-scalar behavior.
     */
    public function test_parse_accepts_valid_array_with_shallow_objects(): void
    {
        $object = '{ sections: [{ id: 1 }, { children: [{ id: 2 }] }], theme: { name: "Dawn" } }';

        $raw = $this->parser()->parse($object);

        self::assertNotNull($raw);
        self::assertSame('Dawn', $raw->name());
    }

    /**
     * Verify that a malformed array structure fails the entire parse closed.
     */
    public function test_parse_rejects_malformed_array_structure(): void
    {
        $object = '{ theme: { name: "Dawn" }, data: [ { child: 1 } }';

        self::assertNull($this->parser()->parse($object));
    }

    /**
     * Verify that mismatched delimiter types in the root object reject the
     * parse instead of balancing numerically.
     */
    public function test_parse_rejects_mismatched_delimiters_in_root_object(): void
    {
        $object = '{ theme: { name: "Dawn" }, weird: x { ] [ } }';

        self::assertNull($this->parser()->parse($object));
    }

    /**
     * Verify that mismatched delimiter types in a nested object value reject
     * the parse.
     */
    public function test_parse_rejects_mismatched_delimiters_in_nested_object(): void
    {
        $object = '{ theme: { name: "Dawn" }, extra: { junk: x { ] [ } } }';

        self::assertNull($this->parser()->parse($object));
    }

    /**
     * Verify that valid mixed nested objects and arrays remain accepted.
     */
    public function test_parse_accepts_valid_mixed_nested_objects_and_arrays(): void
    {
        $object = '{ theme: { name: "Dawn" }, '
            . 'extra: { items: [{ id: 1 }, { nested: { ok: true } }] } }';

        $raw = $this->parser()->parse($object);

        self::assertNotNull($raw);
        self::assertSame('Dawn', $raw->name());
    }

    /**
     * Verify that a second object after the outer object rejects the parse.
     */
    public function test_parse_rejects_second_object_after_outer_object(): void
    {
        $object = '{ theme: { name: "Dawn" } } { extra: true }';

        self::assertNull($this->parser()->parse($object));
    }

    /**
     * Verify that trailing non-whitespace text after the outer object rejects
     * the parse.
     */
    public function test_parse_rejects_trailing_text_after_outer_object(): void
    {
        $object = '{ theme: { name: "Dawn" } } junk';

        self::assertNull($this->parser()->parse($object));
    }

    /**
     * Verify that whitespace after the outer object is still accepted.
     */
    public function test_parse_accepts_whitespace_after_outer_object(): void
    {
        $object = "{ theme: { name: 'Dawn' } } \t\r\n ";

        $raw = $this->parser()->parse($object);

        self::assertNotNull($raw);
        self::assertSame('Dawn', $raw->name());
    }

    /**
     * Verify that the bare object interior form remains supported.
     */
    public function test_parse_accepts_bare_object_interior(): void
    {
        $object = ' theme: { id: 8, name: "Dawn", role: "main" } ';

        $raw = $this->parser()->parse($object);

        self::assertNotNull($raw);
        self::assertSame('Dawn', $raw->name());
        self::assertSame(8, $raw->id());
        self::assertSame('main', $raw->role());
    }

    /**
     * Verify that extremely deep hostile input is rejected without relying on
     * PHP call-stack recursion.
     */
    public function test_parse_rejects_extremely_deep_input(): void
    {
        $object = $this->objectWithNestedBranch(5000);

        self::assertNull($this->parser()->parse($object));
    }

    /**
     * Verify that large arrays whose object properties fit within the shared
     * MAX_PROPERTIES budget do not disrupt legitimate theme detection.
     */
    public function test_parse_accepts_large_array_property(): void
    {
        $object = '{ sections: '
            . $this->largeArray(ShopifyThemeParser::MAX_PROPERTIES - 3)
            . ', theme: { name: "Dawn" } }';

        $raw = $this->parser()->parse($object);

        self::assertNotNull($raw);
        self::assertSame('Dawn', $raw->name());
    }

    /**
     * Verify that property segments inside an object nested in an array count
     * toward the global MAX_PROPERTIES budget.
     */
    public function test_parse_rejects_array_object_exceeding_property_limit(): void
    {
        $object = '{ theme: { name: "Dawn" }, data: [ '
            . $this->objectWithScalarProperties(ShopifyThemeParser::MAX_PROPERTIES + 1)
            . ' ] }';

        self::assertNull($this->parser()->parse($object));
    }

    /**
     * Verify that a property count exactly at the maximum is accepted.
     */
    public function test_parse_accepts_property_count_at_limit(): void
    {
        $object = $this->objectWithProperties(ShopifyThemeParser::MAX_PROPERTIES - 1);

        $raw = $this->parser()->parse($object);

        self::assertNotNull($raw);
        self::assertSame('Dawn', $raw->name());
    }

    /**
     * Verify that one property beyond the maximum rejects the whole parse.
     */
    public function test_parse_rejects_excessive_property_count(): void
    {
        $object = $this->objectWithProperties(ShopifyThemeParser::MAX_PROPERTIES);

        self::assertNull($this->parser()->parse($object));
    }

    /**
     * Verify that the property budget is shared by every object in the graph,
     * not reset for each nested object.
     */
    public function test_parse_counts_properties_across_nested_objects(): void
    {
        $nestedProperties = ShopifyThemeParser::MAX_PROPERTIES - 1;
        $parts = ['theme: { name: "Dawn" }'];

        for ($i = 1; $i <= $nestedProperties; $i++) {
            $parts[] = 'p' . $i . ': ' . $i;
        }

        $object = '{ nested: { ' . implode(', ', $parts) . ' } }';

        self::assertNull($this->parser()->parse($object));
    }

    /**
     * Verify that input exactly at the byte limit is accepted.
     */
    public function test_parse_accepts_input_at_byte_limit(): void
    {
        $object = str_pad(
            '{ theme: { name: "Dawn" } }',
            ShopifyThemeParser::MAX_INPUT_BYTES,
            ' ',
            STR_PAD_RIGHT,
        );

        $raw = $this->parser()->parse($object);

        self::assertSame(ShopifyThemeParser::MAX_INPUT_BYTES, strlen($object));
        self::assertNotNull($raw);
        self::assertSame('Dawn', $raw->name());
    }

    /**
     * Verify that oversized input is rejected before any parsing is attempted.
     */
    public function test_parse_rejects_input_above_byte_limit(): void
    {
        $object = str_repeat('a', ShopifyThemeParser::MAX_INPUT_BYTES + 1);

        self::assertNull($this->parser()->parse($object));
    }

    /**
     * Verify that malformed nested structures fail closed.
     */
    public function test_parse_rejects_malformed_nested_structure(): void
    {
        $object = '{ junk: { broken: "unterminated, theme: { name: "Dawn" } }';

        self::assertNull($this->parser()->parse($object));
    }

    /**
     * Create the parser under test.
     */
    private function parser(): ShopifyThemeParser
    {
        return new ShopifyThemeParser();
    }

    /**
     * Build a valid theme object with a nested branch before the theme.
     *
     * The root object is depth 1. Passing MAX_DEPTH - 1 objects produces an
     * innermost object at depth MAX_DEPTH; passing MAX_DEPTH objects requires
     * a child at depth MAX_DEPTH + 1 and must be rejected.
     */
    private function objectWithNestedBranch(int $objects): string
    {
        return '{ junk: ' . $this->nestedObject($objects) . ', theme: { name: "Dawn" } }';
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

    /**
     * Build a nested array containing a chain of nested objects.
     */
    private function arrayWithNestedObject(int $objects, int $arrayDepth = 1): string
    {
        return str_repeat('[', $arrayDepth)
            . $this->nestedObject($objects)
            . str_repeat(']', $arrayDepth);
    }

    /**
     * Build an object with the requested total number of property segments.
     */
    private function objectWithProperties(int $count): string
    {
        $parts = ['theme: { name: "Dawn" }'];

        for ($i = 1; $i < $count; $i++) {
            $parts[] = 'p' . $i . ': ' . $i;
        }

        return '{ ' . implode(', ', $parts) . ' }';
    }

    /**
     * Build an object with the requested number of scalar properties.
     */
    private function objectWithScalarProperties(int $count): string
    {
        $parts = [];

        for ($i = 1; $i <= $count; $i++) {
            $parts[] = 'p' . $i . ': ' . $i;
        }

        return '{ ' . implode(', ', $parts) . ' }';
    }

    /**
     * Build an array property with the requested number of object elements.
     */
    private function largeArray(int $items): string
    {
        $elements = [];

        for ($i = 0; $i < $items; $i++) {
            $elements[] = '{ id: ' . $i . ' }';
        }

        return '[' . implode(', ', $elements) . ']';
    }
}
