<?php

declare(strict_types=1);

namespace Kaly\Tpl;

/**
 * Best-effort runtime value to PHPDoc type inference for template docblocks.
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

        return match (true) {
            is_array($value) => 'array',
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

        return sprintf('callable(%s): %s', implode(', ', $parameters), $returnType);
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
            return $scope?->getName();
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
