<?php

declare(strict_types=1);

namespace Kaly\Tpl;

/**
 * Finds the variables a template actually references, using the PHP tokenizer.
 *
 * Mentions inside the leading docblock, comments and single-quoted strings do not
 * count (they are not `T_VARIABLE` tokens); interpolated variables in double-quoted
 * strings and heredocs do.
 *
 * @internal
 */
final readonly class TemplateVariableScanner
{
    /** @return array<string, true> */
    public static function referencedVariables(string $contents): array
    {
        $referenced = [];
        $inHeader = true;

        foreach (token_get_all($contents) as $token) {
            if (
                $inHeader
                && is_array($token)
                && in_array($token[0], [\T_OPEN_TAG, \T_WHITESPACE, \T_COMMENT, \T_DOC_COMMENT], true)
            ) {
                continue;
            }

            $inHeader = false;
            if (is_array($token) && $token[0] === \T_VARIABLE) {
                $referenced[substr($token[1], 1)] = true;
            }
        }

        return $referenced;
    }
}
