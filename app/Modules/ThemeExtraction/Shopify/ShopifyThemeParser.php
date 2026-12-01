<?php

declare(strict_types=1);

namespace App\Modules\ThemeExtraction\Shopify;

use stdClass;

/**
 * Parses the raw theme metadata from a window.Shopify object literal.
 *
 * ShopifyThemeParser is responsible only for extracting the raw theme
 * metadata fields declared inside a window.Shopify object body. It accepts
 * the text of a JavaScript object literal (with braces), inspects only the
 * top-level `theme` property, and returns the recognized fields — name,
 * id, and role — wrapped in a RawShopifyThemeMetadata transport object. It
 * never executes the object, never validates or normalizes values, and
 * never performs any mapping.
 *
 * Rules:
 *
 * - The input may be a full object literal (braces included) or its bare
 *   interior; a braced literal must have balanced braces.
 * - Only the top-level `theme` property is inspected; all other properties
 *   are consumed without interpretation.
 * - String literals may be single- or double-quoted and are unescaped.
 * - A theme property that is missing or not an object yields null.
 * - A malformed object literal yields null.
 * - Unparseable values other than theme are ignored, never guessed.
 * - Input larger than MAX_INPUT_BYTES is rejected before scanning.
 * - Object graphs deeper than MAX_DEPTH or with more than MAX_PROPERTIES
 *   property nodes are rejected as a whole; no partial result is returned.
 * - Objects nested inside arrays count toward both MAX_DEPTH and
 *   MAX_PROPERTIES even though arrays themselves remain unsupported scalar
 *   values that resolve to null.
 *
 * Design philosophy:
 *
 * - Parser: it extracts raw data only and performs no interpretation.
 * - Single Responsibility Principle: extracting the raw theme fields is
 *   the only concern. It performs no validation, no normalization, no
 *   mapping, no HTTP requests, and no confidence calculation.
 * - String-aware scanning: values are parsed with lightweight matching
 *   that is aware of string literals, quoted keys, and brace depth; the
 *   object is never evaluated and never parsed with one large regular
 *   expression.
 * - Bounded iterative traversal: nested objects are processed through an
 *   explicit stack, so hostile input cannot exhaust the PHP call stack or
 *   force unbounded work. Every branch is inspected before success is
 *   reported, and any limit violation fails the entire parse.
 * - Stateless, deterministic, and side-effect free: given the same object
 *   text, it always returns the same fields.
 * - Dependency Injection friendly: it needs no collaborators and depends
 *   only on the object text it receives.
 *
 * The class creates no ThemeMetadata, knows nothing about
 * ThemeExtractionResult, and contains no Shopify business rules.
 *
 * @phpstan-type ObjectTask array{type: 'object', markerId: int, interior: string, depth: int}
 * @phpstan-type FinalizeTask array{type: 'finalize', markerId: int, properties: array<string, mixed>}
 * @phpstan-type ParseTask ObjectTask|FinalizeTask
 */
final readonly class ShopifyThemeParser
{
    /**
     * Maximum object depth. The root object is depth 1; depth 32 is allowed,
     * while a nested object at depth 33 is rejected.
     */
    public const MAX_DEPTH = 32;

    /**
     * Maximum number of non-empty property segments processed across the
     * complete object graph, including duplicate and unparseable segments
     * and object literals nested inside unsupported array values.
     */
    public const MAX_PROPERTIES = 1024;

    /**
     * Maximum number of bytes accepted for one object body.
     */
    public const MAX_INPUT_BYTES = 262144;

    /**
     * Parse the raw theme metadata from the given object literal.
     *
     * @param string $objectText The text of a window.Shopify object
     *                           literal (braces included) or its interior.
     *
     * @return RawShopifyThemeMetadata|null The raw theme metadata, or null
     *                                      when the input is malformed,
     *                                      oversized, too deeply nested, or
     *                                      carries no theme object.
     */
    public function parse(string $objectText): ?RawShopifyThemeMetadata
    {
        if (strlen($objectText) > self::MAX_INPUT_BYTES) {
            return null;
        }

        $interior = $this->objectInterior($objectText);

        if ($interior === null) {
            return null;
        }

        $properties = $this->parseObjectGraph($interior);

        if ($properties === null) {
            return null;
        }

        $theme = $properties['theme'] ?? null;

        if (!is_array($theme)) {
            return null;
        }

        $name = isset($theme['name']) && is_string($theme['name']) ? $theme['name'] : null;
        $role = isset($theme['role']) && is_string($theme['role']) ? $theme['role'] : null;
        $id = $theme['id'] ?? null;

        if (!is_int($id) && !is_string($id)) {
            $id = null;
        }

        return new RawShopifyThemeMetadata(
            name: $name,
            id: $id,
            role: $role,
        );
    }

    /**
     * Traverse the complete object graph iteratively.
     *
     * Each object is parsed into a property array. Nested objects are
     * represented by temporary stdClass markers while their interiors are
     * queued for processing. A finalize task is queued below a parent's
     * child tasks, so child results are always available before the parent
     * is finalized. Markers are then replaced in child-before-parent order,
     * avoiding recursive resolution or PHP call recursion.
     *
     * @return array<string, mixed>|null The resolved root properties, or
     *                                   null when a safety limit is exceeded.
     */
    private function parseObjectGraph(string $interior): ?array
    {
        $rootMarker = new stdClass();
        $rootMarkerId = spl_object_id($rootMarker);

        /** @var array<int, stdClass> $markers */
        $markers = [$rootMarkerId => $rootMarker];
        $propertyCount = 0;

        /** @var list<ParseTask> $stack */
        $stack = [[
            'type' => 'object',
            'markerId' => $rootMarkerId,
            'interior' => $interior,
            'depth' => 1,
        ]];

        /** @var array<int, array<string, mixed>> $results */
        $results = [];

        while ($stack !== []) {
            $task = array_pop($stack);

            if ($task['type'] === 'object') {
                $parsed = $this->parseObject(
                    $task['interior'],
                    $task['depth'],
                    $propertyCount,
                    $markers,
                );

                if ($parsed === null) {
                    return null;
                }

                $stack[] = [
                    'type' => 'finalize',
                    'markerId' => $task['markerId'],
                    'properties' => $parsed['properties'],
                ];

                foreach ($parsed['childTasks'] as $childTask) {
                    $stack[] = $childTask;
                }

                continue;
            }

            $results[$task['markerId']] = $task['properties'];
        }

        if (!array_key_exists($rootMarkerId, $results)) {
            return null;
        }

        /** @var array<int, array<string, mixed>> $resolved */
        $resolved = [];

        foreach ($results as $markerId => $properties) {
            $resolvedProperties = $this->replaceObjectMarkers($properties, $resolved);

            if ($resolvedProperties === null) {
                return null;
            }

            $resolved[$markerId] = $resolvedProperties;
        }

        return $this->replaceObjectMarkers($results[$rootMarkerId], $resolved);
    }

    /**
     * Replace nested object markers with their resolved property arrays.
     *
     * @param array<string, mixed>          $properties The properties to resolve.
     * @param array<int, array<string, mixed>> $results Already resolved child results.
     *
     * @return array<string, mixed>|null The resolved properties, or null when
     *                                   a marker has no result.
     */
    private function replaceObjectMarkers(array $properties, array $results): ?array
    {
        foreach ($properties as $key => $value) {
            if (!$value instanceof stdClass) {
                continue;
            }

            $markerId = spl_object_id($value);

            if (!array_key_exists($markerId, $results)) {
                return null;
            }

            $properties[$key] = $results[$markerId];
        }

        return $properties;
    }

    /**
     * Extract the interior of the outer object literal.
     *
     * Accepts both the full object literal (braces included) and its bare
     * interior: when the text does not start with an opening brace it is
     * treated as the interior directly. For a braced literal, the first
     * opening brace outside any string literal and its matching closing
     * brace delimit the interior. Returns null when the text is empty, a
     * braced literal never balances, or non-whitespace text follows the
     * matching outer closing brace.
     *
     * @param string $objectText The object literal text.
     *
     * @return string|null The outer object interior, or null when malformed.
     */
    private function objectInterior(string $objectText): ?string
    {
        $trimmed = trim($objectText);

        if ($trimmed === '') {
            return null;
        }

        if ($trimmed[0] !== '{') {
            return $trimmed;
        }

        $length = strlen($objectText);

        $open = $this->indexOfBrace($objectText, $length);

        if ($open === null) {
            return null;
        }

        $close = $this->matchingBrace($objectText, $open + 1, $length);

        if ($close === null) {
            return null;
        }

        if (trim(substr($objectText, $close + 1)) !== '') {
            return null;
        }

        return substr($objectText, $open + 1, $close - $open - 1);
    }

    /**
     * Return the offset of the first unquoted opening brace.
     *
     * @param string $text   The text to scan.
     * @param int    $length The length of the text.
     *
     * @return int|null The offset of the opening brace, or null when none
     *                  exists outside a string literal.
     */
    private function indexOfBrace(string $text, int $length): ?int
    {
        for ($i = 0; $i < $length; $i++) {
            $char = $text[$i];

            if ($char === '"' || $char === "'") {
                $i = $this->endOfString($text, $i + 1, $length, $char);

                if ($i === null) {
                    return null;
                }

                continue;
            }

            if ($char === '{') {
                return $i;
            }
        }

        return null;
    }

    /**
     * Return the offset of the brace matching the opening brace.
     *
     * @param string $text    The text to scan.
     * @param int    $start   The offset after the opening brace.
     * @param int    $length  The length of the text.
     *
     * @return int|null The offset of the matching closing brace, or null
     *                  when the braces never balance.
     */
    private function matchingBrace(string $text, int $start, int $length): ?int
    {
        $depth = 1;

        for ($i = $start; $i < $length; $i++) {
            $char = $text[$i];

            if ($char === '"' || $char === "'") {
                $end = $this->endOfString($text, $i + 1, $length, $char);

                if ($end === null) {
                    return null;
                }

                $i = $end;

                continue;
            }

            if ($char === '{') {
                $depth++;

                continue;
            }

            if ($char === '}') {
                $depth--;

                if ($depth === 0) {
                    return $i;
                }
            }
        }

        return null;
    }

    /**
     * Return the offset of the closing quote of a string literal.
     *
     * @param string $text   The text to scan.
     * @param int    $start  The offset after the opening quote.
     * @param int    $length The length of the text.
     * @param string $quote  The quote character.
     *
     * @return int|null The offset of the closing quote, or null when the
     *                  string is unterminated.
     */
    private function endOfString(string $text, int $start, int $length, string $quote): ?int
    {
        for ($i = $start; $i < $length; $i++) {
            if ($text[$i] === '\\') {
                $i++;

                continue;
            }

            if ($text[$i] === $quote) {
                return $i;
            }
        }

        return null;
    }

    /**
     * Parse the properties of one object interior.
     *
     * Splits the interior at top-level commas (outside strings and nested
     * braces and brackets), splits each segment into a key and a value at
     * the first top-level colon, and queues nested object values. The first
     * occurrence of a key wins. Delimiters are tracked as an explicit stack,
     * so mismatched, unmatched, or unclosed braces and brackets reject the
     * object.
     *
     * @param array<int, stdClass> $markers Markers kept alive for the traversal.
     *
     * @return array{properties: array<string, mixed>, childTasks: list<ObjectTask>}|null
     *         The parsed properties and nested object tasks, or null when a
     *         safety limit is exceeded.
     */
    private function parseObject(string $interior, int $depth, int &$propertyCount, array &$markers): ?array
    {
        $properties = [];
        /** @var list<ObjectTask> $childTasks */
        $childTasks = [];
        $length = strlen($interior);
        /** @var list<string> $delimiters */
        $delimiters = [];
        $quote = null;
        $escaped = false;
        $segmentStart = 0;

        for ($i = 0; $i < $length; $i++) {
            $char = $interior[$i];

            if ($quote !== null) {
                if ($escaped) {
                    $escaped = false;
                } elseif ($char === '\\') {
                    $escaped = true;
                } elseif ($char === $quote) {
                    $quote = null;
                }

                continue;
            }

            if ($char === '"' || $char === "'") {
                $quote = $char;

                continue;
            }

            if ($char === '{' || $char === '[') {
                $delimiters[] = $char;

                continue;
            }

            if ($char === '}' || $char === ']') {
                $opener = array_pop($delimiters);

                if (
                    $opener === null
                    || ($char === '}' && $opener !== '{')
                    || ($char === ']' && $opener !== '[')
                ) {
                    return null;
                }

                continue;
            }

            if ($char === ',' && $delimiters === []) {
                if (
                    !$this->addProperty(
                        $properties,
                        substr($interior, $segmentStart, $i - $segmentStart),
                        $depth,
                        $propertyCount,
                        $markers,
                        $childTasks,
                    )
                ) {
                    return null;
                }

                $segmentStart = $i + 1;
            }
        }

        if (
            !$this->addProperty(
                $properties,
                substr($interior, $segmentStart),
                $depth,
                $propertyCount,
                $markers,
                $childTasks,
            )
        ) {
            return null;
        }

        if ($delimiters !== []) {
            return null;
        }

        return [
            'properties' => $properties,
            'childTasks' => $childTasks,
        ];
    }

    /**
     * Parse a single key/value segment into the properties array.
     *
     * Duplicate keys keep their first value, but duplicate object branches
     * are still queued so their depth and property budgets are validated.
     *
     * @param array<string, mixed> $properties   The properties collected so far.
     * @param array<int, stdClass> $markers      Markers kept alive for the traversal.
     * @param list<ObjectTask>     $childTasks   Nested object tasks to process.
     *
     * @return bool False when a safety limit is exceeded; otherwise true.
     */
    private function addProperty(
        array &$properties,
        string $segment,
        int $depth,
        int &$propertyCount,
        array &$markers,
        array &$childTasks,
    ): bool {
        $segment = trim($segment);

        if ($segment === '') {
            return true;
        }

        if (!$this->consumePropertySegment($propertyCount)) {
            return false;
        }

        $colon = $this->indexOfColon($segment);

        if ($colon === null) {
            return true;
        }

        $key = $this->parseKey(substr($segment, 0, $colon));

        if ($key === null) {
            return true;
        }

        $valueText = trim(substr($segment, $colon + 1));

        if ($valueText !== '' && $valueText[0] === '[') {
            if (!$this->arrayWithinLimits($valueText, $depth, $propertyCount)) {
                return false;
            }

            if (!array_key_exists($key, $properties)) {
                $properties[$key] = null;
            }

            return true;
        }

        if ($valueText !== '' && $valueText[0] === '{') {
            if ($depth >= self::MAX_DEPTH) {
                return false;
            }

            $valueInterior = $this->objectInterior($valueText);

            if ($valueInterior === null) {
                return false;
            }

            $isDuplicate = array_key_exists($key, $properties);

            $marker = new stdClass();
            $markerId = spl_object_id($marker);
            $markers[$markerId] = $marker;
            $childTasks[] = [
                'type' => 'object',
                'markerId' => $markerId,
                'interior' => $valueInterior,
                'depth' => $depth + 1,
            ];

            if (!$isDuplicate) {
                $properties[$key] = $marker;
            }

            return true;
        }

        if (array_key_exists($key, $properties)) {
            return true;
        }

        $properties[$key] = $this->parseScalarValue($valueText);

        return true;
    }

    /**
     * Verify that an array value is structurally valid and within the depth
     * and global property limits.
     *
     * Arrays are unsupported scalar values and still resolve to null. This
     * scan accounts for every object literal they contain: their object depth
     * and non-empty property segments are charged to the same global budget
     * as parsed objects. Objects inside arrays are scanned only here, so they
     * are never counted twice. Unbalanced or mismatched brackets, braces, and
     * strings fail closed.
     *
     * @param string $text          The array value text.
     * @param int    $depth         The depth of the object containing the array.
     * @param int    $propertyCount The global property segment count.
     *
     * @return bool True when the array is well formed and every nested object
     *              is within the safety limits; otherwise false.
     */
    private function arrayWithinLimits(string $text, int $depth, int &$propertyCount): bool
    {
        $length = strlen($text);
        $quote = null;
        $escaped = false;

        /** @var list<array{delimiter: string, hasContent: bool}> $stack */
        $stack = [];
        $objectDepth = 0;

        for ($i = 0; $i < $length; $i++) {
            $char = $text[$i];

            if ($quote !== null) {
                if ($escaped) {
                    $escaped = false;
                } elseif ($char === '\\') {
                    $escaped = true;
                } elseif ($char === $quote) {
                    $quote = null;
                }

                continue;
            }

            if ($char === '"' || $char === "'") {
                $this->markObjectContent($stack);
                $quote = $char;

                continue;
            }

            if ($char === '{' || $char === '[') {
                $this->markObjectContent($stack);
                $stack[] = ['delimiter' => $char, 'hasContent' => false];

                if ($char === '{') {
                    $objectDepth++;

                    if ($depth + $objectDepth > self::MAX_DEPTH) {
                        return false;
                    }
                }

                continue;
            }

            if ($char === '}' || $char === ']') {
                $frame = array_pop($stack);

                if (
                    $frame === null
                    || ($char === '}' && $frame['delimiter'] !== '{')
                    || ($char === ']' && $frame['delimiter'] !== '[')
                ) {
                    return false;
                }

                if ($frame['delimiter'] === '{') {
                    $objectDepth--;

                    if (
                        $frame['hasContent']
                        && !$this->consumePropertySegment($propertyCount)
                    ) {
                        return false;
                    }
                }

                continue;
            }

            if ($char === ',') {
                $top = count($stack) - 1;

                if ($top >= 0 && $stack[$top]['delimiter'] === '{') {
                    $hasContent = $stack[$top]['hasContent'];
                    $stack[$top]['hasContent'] = false;

                    if ($hasContent && !$this->consumePropertySegment($propertyCount)) {
                        return false;
                    }
                }

                continue;
            }

            if ($stack === []) {
                if (!str_contains(" \t\r\n", $char)) {
                    return false;
                }

                continue;
            }

            $top = count($stack) - 1;

            if ($stack[$top]['delimiter'] === '{' && !str_contains(" \t\r\n", $char)) {
                $stack[$top]['hasContent'] = true;
            }
        }

        return $quote === null && $stack === [];
    }

    /**
     * Mark the current object property segment as non-empty.
     *
     * Array frames are ignored; only object frames own property segments.
     *
     * @param list<array{delimiter: string, hasContent: bool}> $stack
     */
    private function markObjectContent(array &$stack): void
    {
        $top = count($stack) - 1;

        if ($top >= 0 && $stack[$top]['delimiter'] === '{') {
            $stack[$top]['hasContent'] = true;
        }
    }

    /**
     * Charge one non-empty property segment to the global budget.
     *
     * @param int $propertyCount The global property segment count.
     *
     * @return bool False when the budget is exhausted; otherwise true.
     */
    private function consumePropertySegment(int &$propertyCount): bool
    {
        if ($propertyCount >= self::MAX_PROPERTIES) {
            return false;
        }

        $propertyCount++;

        return true;
    }

    /**
     * Return the offset of the first unquoted colon in a segment.
     *
     * @param string $segment The key/value segment.
     *
     * @return int|null The offset of the colon, or null when none exists
     *                  outside a string literal.
     */
    private function indexOfColon(string $segment): ?int
    {
        $length = strlen($segment);

        for ($i = 0; $i < $length; $i++) {
            $char = $segment[$i];

            if ($char === '"' || $char === "'") {
                $end = $this->endOfString($segment, $i + 1, $length, $char);

                if ($end === null) {
                    return null;
                }

                $i = $end;

                continue;
            }

            if ($char === ':') {
                return $i;
            }
        }

        return null;
    }

    /**
     * Parse a property key.
     *
     * A key is either a quoted string literal or a JavaScript identifier.
     * Returns null when the text is neither.
     *
     * @param string $text The key text.
     *
     * @return string|null The parsed key, or null when unparseable.
     */
    private function parseKey(string $text): ?string
    {
        $text = trim($text);

        if ($text === '') {
            return null;
        }

        if ($text[0] === '"' || $text[0] === "'") {
            return $this->readString($text);
        }

        if (preg_match('/^[A-Za-z_$][A-Za-z0-9_$]*$/', $text) === 1) {
            return $text;
        }

        return null;
    }

    /**
     * Parse a scalar property value.
     *
     * Handles string literals, booleans, null, and numbers. Unparseable
     * values yield null; they are skipped, never guessed. Nested objects are
     * queued by addProperty() instead of being parsed recursively here.
     *
     * @param string $text The value text.
     *
     * @return mixed The parsed value, or null when unparseable.
     */
    private function parseScalarValue(string $text): mixed
    {
        $text = trim($text);

        if ($text === '') {
            return null;
        }

        if ($text[0] === '"' || $text[0] === "'") {
            return $this->readString($text);
        }

        if ($text === 'true') {
            return true;
        }

        if ($text === 'false') {
            return false;
        }

        if ($text === 'null') {
            return null;
        }

        if (preg_match('/^-?\d+(\.\d+)?$/', $text) === 1) {
            return str_contains($text, '.') ? (float) $text : (int) $text;
        }

        return null;
    }

    /**
     * Read and unescape a quoted string literal.
     *
     * The first character must be the opening quote. Returns null when the
     * string is unterminated or not a single string literal.
     *
     * @param string $text The string literal text.
     *
     * @return string|null The unescaped string value, or null when
     *                     malformed.
     */
    private function readString(string $text): ?string
    {
        $quote = $text[0];
        $length = strlen($text);

        for ($i = 1; $i < $length; $i++) {
            if ($text[$i] === '\\') {
                $i++;

                continue;
            }

            if ($text[$i] === $quote) {
                return $this->unescapeString(substr($text, 1, $i - 1));
            }
        }

        return null;
    }

    /**
     * Unescape the interior of a quoted string literal.
     *
     * Resolves the JSON and JavaScript escape sequences for quotes,
     * backslashes, slashes, and the common control characters. Unknown
     * escape sequences are preserved literally.
     *
     * @param string $value The raw string interior.
     *
     * @return string The unescaped string value.
     */
    private function unescapeString(string $value): string
    {
        $escapes = [
            '\\\\' => '\\',
            '\\"' => '"',
            "\\'" => "'",
            '\\/' => '/',
            '\\n' => "\n",
            '\\t' => "\t",
            '\\r' => "\r",
            '\\b' => "\x08",
            '\\f' => "\x0C",
        ];

        return strtr($value, $escapes);
    }
}
