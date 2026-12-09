<?php

declare(strict_types=1);

namespace Kaly\Tpl;

/**
 * Path containment checks shared by template resolution and docblock rewrites.
 *
 * Roots are normalized with `realpath()`. Matching uses the longest matching root,
 * so nested roots resolve to the most specific registration. Vendor detection
 * looks at the actual file path: a `vendor` segment in the part of the path
 * relative to the matched root means the file lives in a vendored subtree of an
 * otherwise broad root.
 *
 * @internal
 */
final readonly class TemplatePathGuard
{
    /**
     * @param list<string> $roots
     * @return list<string>
     */
    public static function normalizeRoots(array $roots): array
    {
        $normalized = [];
        foreach ($roots as $root) {
            $real = realpath($root);
            if ($real !== false && is_dir($real)) {
                $normalized[] = rtrim($real, DIRECTORY_SEPARATOR);
            }
        }

        return $normalized;
    }

    public static function isWithinRoot(string $file, string $root): bool
    {
        $prefix = rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;

        return DIRECTORY_SEPARATOR === '\\'
            ? strcasecmp(substr($file, 0, strlen($prefix)), $prefix) === 0
            : str_starts_with($file, $prefix);
    }

    /**
     * The longest root containing the file, or null when no root contains it.
     *
     * @param list<string> $roots normalized roots
     */
    public static function matchingRoot(string $file, array $roots): ?string
    {
        $resolved = realpath($file);
        $real = $resolved === false ? $file : $resolved;
        $match = null;

        foreach ($roots as $root) {
            if (self::isWithinRoot($real, $root) && ($match === null || strlen($root) > strlen($match))) {
                $match = $root;
            }
        }

        return $match;
    }

    /** Path of the resolved file relative to its root ('' when equal to the root). */
    public static function relativeToRoot(string $file, string $root): string
    {
        $resolved = realpath($file);
        $real = $resolved === false ? $file : $resolved;
        $prefix = rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;

        return substr($real, strlen($prefix));
    }

    public static function hasVendorSegment(string $path): bool
    {
        $segments = preg_split('#[\\\\/]+#', $path);
        $segments = $segments === false ? [] : $segments;

        return in_array('vendor', array_map('strtolower', $segments), true);
    }
}
