<?php

declare(strict_types=1);

namespace Kaly\Tpl;

/**
 * Bounded collection inference and generic collection parsing for managed docblocks.
 *
 * Inference inspects at most {@see self::MAX_SAMPLE} elements and only describes a
 * collection when every inspected element fits the resulting type; anything beyond
 * the bound (or too heterogeneous) stays plain `array` rather than a guess.
 *
 * @internal
 */
final readonly class CollectionDocblockType
{
    private const MAX_SAMPLE = 20;
    private const MAX_UNION = 4;

    /**
     * @param array<array-key, mixed> $value
     * @param callable(mixed): string $inferElement infers one non-array element
     */
    public static function inferArray(array $value, callable $inferElement): string
    {
        $count = count($value);
        if ($count === 0 || $count > self::MAX_SAMPLE) {
            return 'array';
        }

        $isList = array_is_list($value);
        $allStringKeys = true;
        $allIntKeys = true;
        /** @var array<string, true> $elementTypes */
        $elementTypes = [];

        foreach ($value as $key => $element) {
            $allStringKeys = $allStringKeys && is_string($key);
            $allIntKeys = $allIntKeys && is_int($key);
            // Nested collections stay shallow (`array`): describing their elements
            // would multiply the inspection cost for little IDE benefit.
            $elementTypes[is_array($element) ? 'array' : $inferElement($element)] = true;
            if (count($elementTypes) > self::MAX_UNION) {
                return 'array';
            }
        }

        $elementType = implode('|', array_keys($elementTypes));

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
     * The key and value types of a generic collection form, if the type is one.
     *
     * @return array{0: ?string, 1: string}|null
     */
    public static function elementType(string $type): ?array
    {
        $type = self::unwrap($type);

        if (str_ends_with($type, '[]') && !str_contains($type, '<')) {
            return [null, self::unwrap(trim(substr($type, 0, -2)))];
        }

        foreach (['list', 'non-empty-list'] as $base) {
            $args = self::genericArgs($type, $base);
            if ($args !== null && count($args) === 1) {
                return ['int', $args[0]];
            }
        }

        foreach (['array', 'non-empty-array', 'iterable'] as $base) {
            $args = self::genericArgs($type, $base);
            if ($args !== null && count($args) === 2) {
                return [$args[0], $args[1]];
            }
            if ($args !== null && count($args) === 1) {
                return [null, $args[0]];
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

    private static function unwrap(string $type): string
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
