<?php

declare(strict_types=1);

namespace Kaly\Tpl;

/**
 * Collection inference and generic collection parsing for managed docblocks.
 *
 * Inference inspects every element (benchmarked: a 5,000-object list costs ~0.2 ms,
 * a 20,000-string list ~3 ms, in development rendering only) and only describes a
 * collection when every element fits the resulting type. Object element types are
 * inferred once per distinct class. A heterogeneous collection (more than
 * {@see self::MAX_UNION} distinct element types) yields {@see self::UNKNOWN_ELEMENTS},
 * which the merger treats as "array of unknown elements" — distinct from an empty
 * array, which carries no information at all.
 *
 * @internal
 */
final readonly class CollectionDocblockType
{
    /** Inferred type for a non-empty collection whose element types are unknown. */
    public const UNKNOWN_ELEMENTS = 'array<array-key, mixed>';

    private const MAX_UNION = 4;
    private const MAX_SHAPE_FIELDS = 8;

    /**
     * @param array<array-key, mixed> $value
     * @param callable(mixed): string $inferElement infers one non-array element
     */
    public static function inferArray(array $value, callable $inferElement): string
    {
        if ($value === []) {
            return 'array';
        }

        $isList = array_is_list($value);
        $allStringKeys = true;
        $allIntKeys = true;
        $simpleShapeKeys = true;

        foreach (array_keys($value) as $key) {
            $allStringKeys = $allStringKeys && is_string($key);
            $allIntKeys = $allIntKeys && is_int($key);
            $simpleShapeKeys =
                $simpleShapeKeys && is_string($key) && preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $key) === 1;
        }

        /** @var array<string, string> $byClass inferred type per object class */
        $byClass = [];

        // Small string-keyed arrays are usually records in template data. Keeping
        // their keys preserves the information a generic array<string, …> would
        // erase, while nested values remain deliberately shallow. Larger or
        // non-identifier keys fall back to the generic collection forms below.
        if (!$isList && $allStringKeys && $simpleShapeKeys && count($value) <= self::MAX_SHAPE_FIELDS) {
            $fields = [];
            foreach ($value as $key => $element) {
                $fields[] = $key . ': ' . self::inferElementType($element, $inferElement, $byClass);
            }

            return 'array{' . implode(', ', $fields) . '}';
        }

        /** @var array<string, true> $elementTypes */
        $elementTypes = [];

        foreach ($value as $element) {
            $elementTypes[self::inferElementType($element, $inferElement, $byClass)] = true;

            if (count($elementTypes) > self::MAX_UNION) {
                return self::UNKNOWN_ELEMENTS;
            }
        }

        $elementType = CallableDocblockType::formatMembers(array_keys($elementTypes));

        if ($isList) {
            return sprintf('list<%s>', $elementType);
        }

        if ($allStringKeys) {
            return sprintf('array<string, %s>', $elementType);
        }

        if ($allIntKeys) {
            return sprintf('array<int, %s>', $elementType);
        }

        return sprintf('array<array-key, %s>', $elementType);
    }

    /**
     * @param callable(mixed): string $inferElement
     * @param array<string, string> $byClass
     */
    private static function inferElementType(mixed $element, callable $inferElement, array &$byClass): string
    {
        if (is_array($element)) {
            // Nested collections stay shallow (`array`): describing their elements
            // would multiply the inspection cost for little IDE benefit.
            return 'array';
        }

        if (is_object($element) && !$element instanceof \Closure) {
            return $byClass[$element::class] ??= $inferElement($element);
        }

        return $inferElement($element);
    }

    /**
     * The key and value types of a generic collection form, if the type is one.
     *
     * The key distinguishes a `list` (sequential) from an arbitrary integer-keyed
     * array: `list<T>` has key `list`, `T[]` and `array<int, T>` have key `int`.
     *
     * @return array{0: string, 1: string}|null
     */
    public static function elementType(string $type): ?array
    {
        $type = self::unwrap($type);

        if (str_ends_with($type, '[]') && !str_contains($type, '<')) {
            return ['int', self::unwrap(trim(substr($type, 0, -2)))];
        }

        foreach (['list', 'non-empty-list'] as $base) {
            $args = self::genericArgs($type, $base);
            if ($args !== null && count($args) === 1) {
                return ['list', $args[0]];
            }
        }

        foreach (['array', 'non-empty-array', 'iterable'] as $base) {
            $args = self::genericArgs($type, $base);
            if ($args !== null && count($args) === 2) {
                return [$args[0], $args[1]];
            }
            if ($args !== null && count($args) === 1) {
                return ['array-key', $args[0]];
            }
        }

        return null;
    }

    /**
     * Top-level comma-separated arguments of `base<...>`, or null when the type is not
     * exactly that generic form.
     *
     * @return list<string>|null
     */
    private static function genericArgs(string $type, string $base): ?array
    {
        if (!str_starts_with($type, $base . '<') || !str_ends_with($type, '>')) {
            return null;
        }

        $inner = substr($type, strlen($base) + 1, -1);
        $args = [];
        $depth = 0;
        $current = '';
        foreach (str_split($inner) as $char) {
            if ($char === ',' && $depth === 0) {
                $args[] = trim($current);
                $current = '';
                continue;
            }

            $depth += match ($char) {
                '<', '{', '(', '[' => 1,
                '>', '}', ')', ']' => $depth > 0 ? -1 : 0,
                default => 0,
            };
            $current .= $char;
        }
        $args[] = trim($current);

        return $args;
    }

    public static function unwrap(string $type): string
    {
        while (str_starts_with($type, '(') && str_ends_with($type, ')')) {
            $depth = 0;
            foreach (str_split($type) as $index => $char) {
                $depth += match ($char) {
                    '(' => 1,
                    ')' => -1,
                    default => 0,
                };
                if ($depth === 0 && $index < (strlen($type) - 1)) {
                    return $type;
                }
            }
            $type = trim(substr($type, 1, -1));
        }

        return $type;
    }
}
