<?php

declare(strict_types=1);

namespace Kaly\Tpl;

/** @internal */
final class CallableDocblockTypeParser
{
    public static function parse(string $type): ?CallableDocblockType
    {
        $type = trim(self::unwrap($type));
        if (!preg_match('/^(pure-)?callable\b/i', $type, $matches)) {
            return null;
        }

        $pure = ($matches[1] ?? '') !== '';
        $offset = strlen($matches[0]);
        $length = strlen($type);
        while ($offset < $length && ctype_space($type[$offset])) {
            $offset++;
        }

        if ($offset >= $length || $type[$offset] !== '(') {
            return null;
        }

        $close = self::closingParenthesis($type, $offset);
        if ($close === null) {
            return null;
        }

        $rest = trim(substr($type, $close + 1));
        $returnType = 'mixed';
        if ($rest !== '') {
            if (!str_starts_with($rest, ':')) {
                return null;
            }
            $returnType = trim(substr($rest, 1));
            if ($returnType === '') {
                return null;
            }
        }

        $parameters = self::parseParameters(substr($type, $offset + 1, $close - $offset - 1));

        return $parameters === null ? null : new CallableDocblockType($parameters, $returnType, $pure);
    }

    /** @return array{type: string, nullable: bool}|null */
    public static function broadParts(string $type): ?array
    {
        $type = trim(self::unwrap($type));
        $nullable = false;

        if (str_starts_with($type, '?')) {
            $nullable = true;
            $type = trim(self::unwrap(substr($type, 1)));
        }

        if (!in_array(strtolower($type), ['callable', 'pure-callable', 'closure', '\\closure'], true)) {
            return null;
        }

        return ['type' => $type, 'nullable' => $nullable];
    }

    public static function isCallable(string $type): bool
    {
        return preg_match('/^(?:pure-)?callable\b/i', trim(self::unwrap($type))) === 1;
    }

    public static function unwrap(string $type): string
    {
        while (str_starts_with($type, '(') && str_ends_with($type, ')')) {
            $depth = 0;
            $wraps = true;
            foreach (str_split($type) as $index => $char) {
                $depth += match ($char) {
                    '(' => 1,
                    ')' => -1,
                    default => 0,
                };
                if ($depth === 0 && $index < (strlen($type) - 1)) {
                    $wraps = false;
                    break;
                }
            }

            if (!$wraps) {
                return $type;
            }
            $type = trim(substr($type, 1, -1));
        }

        return $type;
    }

    private static function closingParenthesis(string $type, int $offset): ?int
    {
        $depth = 0;
        $length = strlen($type);

        for ($index = $offset; $index < $length; $index++) {
            $depth += match ($type[$index]) {
                '(' => 1,
                ')' => -1,
                default => 0,
            };
            if ($depth === 0) {
                return $index;
            }
        }

        return null;
    }

    /** @return list<array{type: string, optional: bool, variadic: bool}>|null */
    private static function parseParameters(string $parameters): ?array
    {
        if (trim($parameters) === '') {
            return [];
        }

        $parsed = [];
        foreach (self::splitTopLevel($parameters, ',') as $parameter) {
            $parameter = trim($parameter);
            if ($parameter === '') {
                return null;
            }

            $variadic = str_ends_with($parameter, '...');
            if ($variadic) {
                $parameter = trim(substr($parameter, 0, -3));
            }

            $optional = !$variadic && str_ends_with($parameter, '=');
            if ($optional) {
                $parameter = trim(substr($parameter, 0, -1));
            }

            if ($parameter === '' || preg_match('/\$[A-Za-z_][A-Za-z0-9_]*$/', $parameter) === 1) {
                return null;
            }

            $parsed[] = ['type' => $parameter, 'optional' => $optional, 'variadic' => $variadic];
        }

        return $parsed;
    }

    /** @return list<string> */
    private static function splitTopLevel(string $type, string $separator): array
    {
        $types = [];
        $current = '';
        $depth = 0;

        foreach (str_split($type) as $char) {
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
}
