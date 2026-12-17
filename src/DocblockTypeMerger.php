<?php

declare(strict_types=1);

namespace Kaly\Tpl;

/**
 * Merges a written PHPDoc type with a type inferred at runtime, for managed template docblocks.
 *
 * A runtime observation is less precise than a written type, so it widens a type with
 * new members but never degrades a more precise one (`list<User>` stays, `array` is dropped).
 *
 * Refinement branches over unions, intersections, nullables, callables and generic
 * collection forms, so the class-level cyclomatic complexity is inherently above the
 * generic threshold.
 *
 * @mago-expect lint:cyclomatic-complexity
 * @mago-expect lint:kan-defect
 */
final class DocblockTypeMerger
{
    /**
     * Written types that already cover an inferred one, by inferred type: refinements
     * (`list<User>` for `array`) and wider written types (`iterable<int, User>` for `array`).
     * Generic forms (`array<…>`, `int<…>`, `\Foo<…>`) and `T[]` are covered by refines().
     */
    private const REFINEMENTS = [
        'array' => ['array{', 'list', 'non-empty-array', 'non-empty-list', 'iterable'],
        'string' => ['non-empty-string', 'numeric-string', 'class-string', 'literal-string', 'scalar', 'array-key'],
        'int' => [
            'positive-int',
            'negative-int',
            'non-negative-int',
            'non-positive-int',
            'non-zero-int',
            'scalar',
            'numeric',
            'array-key',
        ],
        'float' => ['scalar', 'numeric'],
        'bool' => ['scalar'],
    ];

    public function merge(?string $existing, ?string $observed): string
    {
        $existingTypes = CallableDocblockType::normalizeMembers($this->splitUnion($existing ?? ''));
        $types = array_fill_keys($existingTypes, true);
        $observedTypes = CallableDocblockType::normalizeMembers($this->splitUnion($observed ?? ''));

        foreach ($observedTypes as $type) {
            if ($type === CollectionDocblockType::UNKNOWN_ELEMENTS) {
                // A non-empty collection of unknown elements carries information an
                // empty array does not: it must not silently confirm a previously
                // inferred refined form. The unknown form itself is persisted (never
                // collapsed to bare `array`), so a later homogeneous observation
                // cannot narrow it back. A plain `iterable` already covers this
                // observation; non-collection members (e.g. `null`) are kept.
                $remaining = [];
                foreach ($existingTypes as $existingType) {
                    if (
                        $existingType === 'iterable'
                        || $existingType !== 'array' && CollectionDocblockType::elementType($existingType) === null
                    ) {
                        $remaining[$existingType] = true;
                    }
                }
                $existingTypes = array_keys($remaining);
                $types = array_key_exists('iterable', $remaining)
                    ? $remaining
                    : [CollectionDocblockType::UNKNOWN_ELEMENTS => true] + $remaining;
                continue;
            }

            [$existingTypes, $types] = CallableDocblockType::replaceBroadTypes($existingTypes, $types, $type);

            // A runtime observation is less precise than a written type: compatible manual
            // refinements stay, while incompatible observations accumulate in the union.
            foreach ($existingTypes as $existingType) {
                if ($this->refines($existingType, $type)) {
                    continue 2;
                }
            }

            $types[$type] = true;
        }

        if (count($types) > 1) {
            unset($types['mixed']);

            // A refined collection form makes a bare `array` member redundant
            // (`array|list<User>` should collapse to `list<User>`), and an empty-array
            // observation (`array`) never erases it: refines() above already drops
            // such observations when a precise written form is present.
            if (array_key_exists('array', $types)) {
                foreach (array_keys($types) as $type) {
                    if ($type !== 'array' && CollectionDocblockType::elementType($type) !== null) {
                        unset($types['array']);
                        break;
                    }
                }
            }
        }

        $members = array_keys($types);
        if ($members === []) {
            return 'mixed';
        }

        return CallableDocblockType::formatMembers($members);
    }

    /**
     * Split on a top-level separator only, so `array<string, int|string>` stays whole.
     * Quoted string literals never open or close generic/shape nesting.
     *
     * @return list<string>
     */
    private function splitUnion(string $type, string $separator = '|'): array
    {
        $types = [];
        $current = '';
        $depth = 0;
        $quote = null;
        $escaped = false;

        foreach (str_split($type) as $char) {
            if ($quote !== null) {
                $current .= $char;
                if ($escaped) {
                    $escaped = false;
                } elseif ($char === '\\') {
                    $escaped = true;
                } elseif ($char === $quote) {
                    $quote = null;
                }
                continue;
            }

            if ($char === "'" || $char === '"') {
                $quote = $char;
                $current .= $char;
                continue;
            }

            if ($char === $separator && $depth === 0) {
                $types[] = trim($current);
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
        $types[] = trim($current);

        return array_values(array_filter($types, static fn(string $type): bool => $type !== ''));
    }

    /**
     * Whether a written array shape is compatible with an observed one. The
     * comparison is deliberately limited to keys, optionality and field types:
     * unsupported shape syntax is treated as incompatible instead of guessed.
     */
    private function shapeCoversShape(string $written, string $inferred): bool
    {
        $writtenShape = $this->parseShape($written);
        $inferredShape = $this->parseShape($inferred);
        if ($writtenShape === null || $inferredShape === null) {
            return false;
        }

        if (!$writtenShape['open']) {
            foreach ($inferredShape['fields'] as $key => $_field) {
                if (!array_key_exists($key, $writtenShape['fields'])) {
                    return false;
                }
            }
        }

        foreach ($writtenShape['fields'] as $key => $writtenField) {
            if (!array_key_exists($key, $inferredShape['fields'])) {
                if (!$writtenField['optional']) {
                    return false;
                }
                continue;
            }

            if (!$this->refines($writtenField['type'], $inferredShape['fields'][$key]['type'])) {
                return false;
            }
        }

        return true;
    }

    /** @return array{fields: array<array-key, array{optional: bool, type: string}>, open: bool}|null */
    private function parseShape(string $shape): ?array
    {
        if (!str_starts_with($shape, 'array{') || !str_ends_with($shape, '}')) {
            return null;
        }

        $inner = trim(substr($shape, strlen('array{'), -1));
        if ($inner === '') {
            return null;
        }

        $parts = $this->splitUnion($inner, ',');
        $open = false;
        if ($parts !== [] && trim((string) end($parts)) === '...') {
            $open = true;
            array_pop($parts);
        }
        if ($parts === []) {
            return null;
        }

        $fields = [];
        $implicitIndex = 0;
        foreach ($parts as $field) {
            if (trim($field) === '...') {
                return null;
            }

            $parsed = $this->parseShapeField($field, $implicitIndex);
            if ($parsed === null) {
                return null;
            }
            if (!$parsed['keyed']) {
                $implicitIndex++;
            }
            if (array_key_exists($parsed['key'], $fields)) {
                return null;
            }

            $fields[$parsed['key']] = [
                'optional' => $parsed['optional'],
                'type' => $parsed['type'],
            ];
        }

        return ['fields' => $fields, 'open' => $open];
    }

    /**
     * @return array{keyed: bool, key: int|string, optional: bool, type: string}|null
     */
    private function parseShapeField(string $field, int $implicitIndex): ?array
    {
        $field = trim($field);
        if ($field === '') {
            return null;
        }

        $keyed =
            preg_match("#^((?:'[^']*'|\"[^\"]*\")|-?\\d+|[A-Za-z_][A-Za-z0-9_]*)(\\?)?\\s*:\\s*#", $field, $match)
            === 1;

        $key = $implicitIndex;
        $optional = false;
        $type = $field;

        if ($keyed) {
            $optional = ($match[2] ?? '') === '?';
            $type = trim(substr($field, strlen($match[0])));
            $token = $match[1];

            if (preg_match('/^-?\d+$/', $token) === 1) {
                $key = (int) $token;
            } elseif ($token[0] === "'" || $token[0] === '"') {
                $key = substr($token, 1, -1);
                // Escaping rules inside quoted shape keys are analyzer-specific;
                // keep the parser conservative instead of guessing them.
                if (str_contains($key, '\\')) {
                    return null;
                }
            } else {
                $key = $token;
            }
        }

        if ($type === '') {
            return null;
        }

        return [
            'keyed' => $keyed,
            'key' => $key,
            'optional' => $optional,
            'type' => $type,
        ];
    }

    /**
     * A generic collection covers a fully known closed shape only when every
     * observed key and field type fits the generic key and value types.
     *
     * @param array{0: string, 1: string} $writtenElement
     */
    private function genericCoversShape(array $writtenElement, string $inferred): bool
    {
        $shape = $this->parseShape($inferred);
        if ($shape === null || $shape['open']) {
            return false;
        }

        [$writtenKey, $writtenValue] = $writtenElement;
        foreach ($shape['fields'] as $key => $field) {
            $keyCovers = match ($writtenKey) {
                'array-key', 'mixed' => true,
                'string' => is_string($key),
                'int' => is_int($key),
                default => false,
            };
            if (!$keyCovers || !$this->refines($writtenValue, $field['type'])) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether a written type is a more precise form of an inferred one (`list<User>` for `array`).
     */
    private function refines(string $written, string $inferred): bool
    {
        $written = CollectionDocblockType::unwrap($written);
        if ($written === $inferred) {
            return true;
        }

        if (str_starts_with($written, '?')) {
            return $inferred === 'null' || $this->refines(substr($written, 1), $inferred);
        }

        // A union covers each member; an intersection is more precise than each member.
        foreach (['|', '&'] as $separator) {
            foreach ($this->splitUnion($written, $separator) as $member) {
                if ($member !== $written && $this->refines($member, $inferred)) {
                    return true;
                }
            }
        }

        if ($written === 'object' && str_starts_with($inferred, '\\')) {
            return true;
        }

        $callableRefines = CallableDocblockType::signaturesRefine($written, $inferred, $this->refines(...));
        if ($callableRefines !== null) {
            return $callableRefines;
        }

        if (str_starts_with($written, $inferred . '<')) {
            return true;
        }

        if ($inferred === 'array' && str_ends_with($written, '[]')) {
            return true;
        }

        foreach (self::REFINEMENTS[$inferred] ?? [] as $prefix) {
            if (
                $written === $prefix
                || str_starts_with($written, $prefix . '<')
                || $prefix === 'array{' && str_starts_with($written, $prefix)
            ) {
                return true;
            }
        }

        // A plain written `iterable` covers every iterable observation, including
        // refined array forms inferred from a runtime list.
        if (
            $written === 'iterable'
            && ($inferred === 'iterable' || CollectionDocblockType::elementType($inferred) !== null)
        ) {
            return true;
        }

        // A persisted unknown-elements form covers every collection observation:
        // heterogeneity was already observed, so a later homogeneous (or empty)
        // collection must not narrow it back to a refined form.
        if ($written === CollectionDocblockType::UNKNOWN_ELEMENTS) {
            return $inferred === 'array' || CollectionDocblockType::elementType($inferred) !== null;
        }

        // Generic collection forms refine an observation only when the written key
        // type covers the observed one: a `list` is not an arbitrary integer-keyed
        // array, so `list<T>` does not cover `array<int, T>` — but a written `int`
        // key (including `T[]`) does cover a sequential list, and `array-key`/`mixed`
        // keys cover everything.
        $writtenElement = CollectionDocblockType::elementType($written);
        $inferredElement = CollectionDocblockType::elementType($inferred);
        if (str_starts_with($written, 'array{')) {
            return str_starts_with($inferred, 'array{') && $this->shapeCoversShape($written, $inferred);
        }

        if ($writtenElement !== null && str_starts_with($inferred, 'array{')) {
            return $this->genericCoversShape($writtenElement, $inferred);
        }

        if ($writtenElement !== null && $inferredElement !== null) {
            [$writtenKey, $writtenValue] = $writtenElement;
            [$inferredKey, $inferredValue] = $inferredElement;

            $keyCovers =
                $writtenKey === $inferredKey
                || $writtenKey === 'array-key'
                || $writtenKey === 'mixed'
                || $writtenKey === 'int' && $inferredKey === 'list';

            return $keyCovers && $this->refines($writtenValue, $inferredValue);
        }

        return false;
    }
}
