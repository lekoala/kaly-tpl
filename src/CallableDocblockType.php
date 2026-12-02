<?php

declare(strict_types=1);

namespace Kaly\Tpl;

/**
 * Structural callable type used by managed template docblocks.
 *
 * Comparison is intentionally conservative: callable syntax outside the parsed subset is
 * treated as incompatible instead of being guessed.
 *
 * @internal
 */
final readonly class CallableDocblockType
{
    /**
     * @param list<array{type: string, optional: bool, variadic: bool}> $parameters
     */
    public function __construct(
        public array $parameters,
        public string $returnType,
        public bool $pure,
    ) {}

    public static function parse(string $type): ?self
    {
        return CallableDocblockTypeParser::parse($type);
    }

    /** @return array{type: string, nullable: bool}|null */
    public static function broadParts(string $type): ?array
    {
        return CallableDocblockTypeParser::broadParts($type);
    }

    public static function isCallable(string $type): bool
    {
        return CallableDocblockTypeParser::isCallable($type);
    }

    /**
     * @param list<string> $types
     * @return list<string>
     */
    public static function normalizeMembers(array $types): array
    {
        return array_map(self::normalizeMember(...), $types);
    }

    /**
     * @param list<string> $existingTypes
     * @param array<string, true> $types
     * @return array{list<string>, array<string, true>}
     */
    public static function replaceBroadTypes(array $existingTypes, array $types, string $observed): array
    {
        if (self::parse($observed) === null) {
            return [$existingTypes, $types];
        }

        foreach ($existingTypes as $index => $existingType) {
            $broad = self::broadParts($existingType);
            if ($broad !== null) {
                unset($types[$existingType], $existingTypes[$index]);
                if ($broad['nullable']) {
                    $types['null'] = true;
                }
            }
        }

        return [array_values($existingTypes), $types];
    }

    /** @param list<string> $members */
    public static function formatMembers(array $members): string
    {
        $inUnion = count($members) > 1;

        return implode('|', array_map(fn(string $type): string => $inUnion && self::isCallable($type)
            ? '(' . $type . ')'
            : $type, $members));
    }

    /** @param callable(string, string): bool $refines */
    public static function signaturesRefine(string $written, string $inferred, callable $refines): ?bool
    {
        if (!self::isCallable($written) || !self::isCallable($inferred)) {
            return null;
        }

        $writtenCallable = self::parse($written);
        $inferredCallable = self::parse($inferred);

        return $writtenCallable !== null
        && $inferredCallable !== null
        && $writtenCallable->covers($inferredCallable, $refines);
    }

    /** @param callable(string, string): bool $refines */
    public function covers(self $observed, callable $refines): bool
    {
        if ($this->pure !== $observed->pure || !$this->arityCovers($observed)) {
            return false;
        }

        foreach ($this->parameters as $index => $parameter) {
            $observedParameter = $observed->parameterAt($index);
            if ($observedParameter === null) {
                return false;
            }

            if (
                $parameter['variadic'] && !$observedParameter['variadic']
                || $parameter['optional'] && !$observedParameter['optional'] && !$observedParameter['variadic']
                || !$refines($parameter['type'], $observedParameter['type'])
            ) {
                return false;
            }
        }

        return $refines($this->returnType, $observed->returnType);
    }

    private static function normalizeMember(string $type): string
    {
        $type = trim($type);
        $unwrapped = CallableDocblockTypeParser::unwrap($type);

        if (self::isCallable($unwrapped) || self::broadParts($unwrapped) !== null) {
            return $unwrapped;
        }

        return $type;
    }

    /** @return array{type: string, optional: bool, variadic: bool}|null */
    private function parameterAt(int $index): ?array
    {
        if (array_key_exists($index, $this->parameters)) {
            return $this->parameters[$index];
        }

        $lastIndex = count($this->parameters) - 1;
        if ($lastIndex < 0) {
            return null;
        }

        $last = $this->parameters[$lastIndex];

        return $last['variadic'] ? $last : null;
    }

    private function arityCovers(self $observed): bool
    {
        if ($this->requiredCount() < $observed->requiredCount()) {
            return false;
        }

        $maximum = $this->maximumCount();
        $observedMaximum = $observed->maximumCount();

        return $observedMaximum === null || $maximum !== null && $maximum <= $observedMaximum;
    }

    private function requiredCount(): int
    {
        $count = 0;
        foreach ($this->parameters as $parameter) {
            if (!$parameter['optional'] && !$parameter['variadic']) {
                $count++;
            }
        }

        return $count;
    }

    private function maximumCount(): ?int
    {
        foreach ($this->parameters as $parameter) {
            if ($parameter['variadic']) {
                return null;
            }
        }

        return count($this->parameters);
    }
}
