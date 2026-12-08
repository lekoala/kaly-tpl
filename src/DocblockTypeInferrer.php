<?php

declare(strict_types=1);

namespace Kaly\Tpl;

/**
 * Best-effort runtime value to PHPDoc type inference for template docblocks.
 *
 * Collection inference is deliberately shallow and bounded (see
 * {@see CollectionDocblockType}): every inspected element contributes to the result,
 * and anything beyond the bound (or too heterogeneous to describe honestly) falls
 * back to plain `array` rather than a guessed type.
 */
final class DocblockTypeInferrer
{
    public function infer(mixed $value): string
    {
        if ($value instanceof HtmlView) {
            return '\\' . HtmlView::class;
        }

        if ($value instanceof \Closure) {
            return $this->inferClosure($value);
        }

        if (is_iterable($value) && !is_array($value)) {
            return 'iterable';
        }

        if (is_object($value)) {
            $reflection = new \ReflectionClass($value);
            return $reflection->isAnonymous() ? 'object' : '\\' . $value::class;
        }

        if (is_array($value)) {
            return CollectionDocblockType::inferArray($value, $this->infer(...));
        }

        return match (true) {
            is_string($value) => 'string',
            is_int($value) => 'int',
            is_float($value) => 'float',
            is_bool($value) => 'bool',
            $value === null => 'null',
            default => 'mixed',
        };
    }

    private function inferClosure(\Closure $closure): string
    {
        $reflection = new \ReflectionFunction($closure);
        $scope = $reflection->getClosureScopeClass();
        $parameters = [];

        foreach ($reflection->getParameters() as $parameter) {
            // Mago rejects reference markers in callable types and PHPStan drops them,
            // so a by-reference closure falls back to the broad form.
            if ($parameter->isPassedByReference()) {
                return 'callable';
            }

            $type = $this->typeToDocblock($parameter->getType(), $scope);
            if ($type === null) {
                return 'callable';
            }

            if ($parameter->isVariadic()) {
                $type .= '...';
            } elseif ($parameter->isOptional()) {
                $type .= '=';
            }

            $parameters[] = $type;
        }

        $returnType = $this->typeToDocblock($reflection->getReturnType(), $scope);
        if ($returnType === null) {
            return 'callable';
        }

        return sprintf('callable(%s): %s', implode(', ', $parameters), $this->groupCompoundType($returnType));
    }

    private function groupCompoundType(string $type): string
    {
        if ($this->splitTopLevel($type, '|') > 1 || $this->splitTopLevel($type, '&') > 1) {
            return '(' . $type . ')';
        }

        return $type;
    }

    private function splitTopLevel(string $type, string $separator): int
    {
        $count = 1;
        $depth = 0;

        foreach (str_split($type) as $char) {
            if ($char === $separator && $depth === 0) {
                $count++;
                continue;
            }

            $depth += match ($char) {
                '<', '{', '(', '[' => 1,
                '>', '}', ')', ']' => $depth > 0 ? -1 : 0,
                default => 0,
            };
        }

        return $count;
    }

    /** @param ?\ReflectionClass<object> $scope */
    private function typeToDocblock(?\ReflectionType $type, ?\ReflectionClass $scope): ?string
    {
        if ($type === null) {
            return 'mixed';
        }

        if ($type instanceof \ReflectionNamedType) {
            return $this->namedTypeToDocblock($type, $scope);
        }

        if ($type instanceof \ReflectionUnionType || $type instanceof \ReflectionIntersectionType) {
            $separator = $type instanceof \ReflectionUnionType ? '|' : '&';
            $types = [];

            foreach ($type->getTypes() as $member) {
                $memberType = $this->typeToDocblock($member, $scope);
                if ($memberType === null) {
                    return null;
                }

                if ($member instanceof \ReflectionIntersectionType && $separator === '|') {
                    $memberType = '(' . $memberType . ')';
                }
                $types[] = $memberType;
            }

            return implode($separator, $types);
        }

        return null;
    }

    /** @param ?\ReflectionClass<object> $scope */
    private function namedTypeToDocblock(\ReflectionNamedType $type, ?\ReflectionClass $scope): ?string
    {
        $name = $type->getName();

        if (!$type->isBuiltin()) {
            $resolved = $this->resolveClassName($name, $scope);
            if ($resolved === null) {
                return null;
            }
            $name = '\\' . ltrim($resolved, '\\');
        }

        if ($type->allowsNull() && !in_array(strtolower($name), ['null', 'mixed'], true)) {
            return $name . '|null';
        }

        return $name;
    }

    /** @param ?\ReflectionClass<object> $scope */
    private function resolveClassName(string $name, ?\ReflectionClass $scope): ?string
    {
        $lower = strtolower($name);
        if ($lower === 'self') {
            if ($scope === null || $scope->isAnonymous()) {
                return null;
            }

            return $scope->getName();
        }
        if ($lower === 'parent') {
            $parent = $scope?->getParentClass();
            return $parent instanceof \ReflectionClass ? $parent->getName() : null;
        }
        if ($lower === 'static') {
            return null;
        }

        return $name;
    }
}
