<?php

declare(strict_types=1);

namespace Kaly\Tpl;

/**
 * Adds or updates managed template docblocks in development.
 *
 * Only docblocks marked with `@kaly-template` are synchronized. Manual docblocks
 * without the marker are left untouched, and a hand-written
 * `@var \Kaly\Tpl\HtmlView $v` without the marker opts the template out entirely.
 *
 * Source modification can be restricted to explicit template roots: when allowed
 * roots are given, files outside them are never written. Read-only files and failed
 * writes are reported by returning false instead of throwing, so a docblock refresh
 * never breaks an otherwise valid render.
 *
 * Header extraction, merging and root checks branch over the managed/manual/absent
 * header forms, so the class-level cyclomatic complexity is inherently above the
 * generic threshold.
 *
 * @mago-expect lint:cyclomatic-complexity
 */
final readonly class TemplateDocblocker
{
    private const MARKER = '@kaly-template';

    /** @var list<string>|null */
    private ?array $allowedRoots;

    /**
     * @param list<string>|null $allowedRoots template roots that may be rewritten;
     *                                        null (default) allows any file, an empty
     *                                        list allows none
     */
    public function __construct(
        private DocblockTypeInferrer $inferrer = new DocblockTypeInferrer(),
        private bool $syncManagedBlocks = true,
        private DocblockTypeMerger $merger = new DocblockTypeMerger(),
        ?array $allowedRoots = null,
    ) {
        $this->allowedRoots = $allowedRoots === null ? null : $this->normalizeRoots($allowedRoots);
    }

    /** @param list<string>|null $allowedRoots */
    public static function ensureOnly(?array $allowedRoots = null): self
    {
        return new self(syncManagedBlocks: false, allowedRoots: $allowedRoots);
    }

    /** @param list<string>|null $allowedRoots */
    public static function syncManaged(?array $allowedRoots = null): self
    {
        return new self(syncManagedBlocks: true, allowedRoots: $allowedRoots);
    }

    /**
     * @param array<string, mixed> $data
     * @param list<string> $conditionalNames shared/global variables documented only
     *                                       when the template source references them
     */
    public function update(string $file, array $data, array $conditionalNames = []): bool
    {
        if (!$this->isAllowed($file) || !is_writable($file)) {
            return false;
        }

        $contents = file_get_contents($file);
        if ($contents === false) {
            throw new \RuntimeException(sprintf('Unable to read template "%s".', $file));
        }

        $referenced = TemplateVariableScanner::referencedVariables($contents);
        $conditional = array_fill_keys($conditionalNames, true);
        $vars = $this->variablesFromData($data, $conditional, $referenced);
        $newContents = $this->replaceOrPrepend($contents, $vars, $conditional, $referenced);

        if ($newContents === $contents) {
            return false;
        }

        if (file_put_contents($file, $newContents, LOCK_EX) === false) {
            return false;
        }

        if (function_exists('opcache_invalidate')) {
            opcache_invalidate($file, true);
        }

        return true;
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, true> $conditional
     * @param array<string, true> $referenced
     * @return array<string, string>
     */
    private function variablesFromData(array $data, array $conditional, array $referenced): array
    {
        $vars = ['v' => '\\' . HtmlView::class];

        foreach ($data as $name => $value) {
            $name = (string) $name;
            if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $name)) {
                continue;
            }

            if (array_key_exists($name, $conditional) && !array_key_exists($name, $referenced)) {
                continue;
            }

            $vars[$name] = $this->inferrer->infer($value);
        }

        return $vars;
    }

    /**
     * @param array<string, string> $vars
     * @param array<string, true> $conditional
     * @param array<string, true> $referenced
     */
    private function replaceOrPrepend(string $contents, array $vars, array $conditional, array $referenced): string
    {
        if ($this->hasViewRuntimeDocblock($contents) && !str_contains($contents, self::MARKER)) {
            return $contents;
        }

        $managed = $this->extractManagedDocblock($contents);

        if ($managed !== null) {
            if (!$this->syncManagedBlocks) {
                return $contents;
            }

            [$existing, $descriptions, $otherLines] = $this->parseDocblock($managed);
            $merged = $this->mergeVariables($existing, $vars, $conditional, $referenced, $descriptions);

            return $this->composeHeader(
                $this->stripManagedHeader($contents),
                $this->buildDocblock($merged, $descriptions, $otherLines),
            );
        }

        return $this->composeHeader($contents, $this->buildDocblock($vars));
    }

    private function extractManagedDocblock(string $contents): ?string
    {
        if (preg_match('/\A<\?php[ \t]*(?:\r?\n[ \t]*)*(\/\*\*.*?@kaly-template.*?\*\/)/s', $contents, $matches)) {
            return $matches[1];
        }

        return null;
    }

    private function stripManagedHeader(string $contents): string
    {
        $stripped = preg_replace(
            '/\A<\?php[ \t]*(?:\r?\n[ \t]*)*\/\*\*.*?@kaly-template.*?\*\/[ \t]*(?:\r?\n[ \t]*)*\?>(?:[ \t]*\r?\n)?/s',
            '',
            $contents,
            1,
        );
        if ($stripped !== null && $stripped !== $contents) {
            return $stripped;
        }

        $stripped = preg_replace(
            '/\A<\?php[ \t]*(?:\r?\n[ \t]*)*\/\*\*.*?@kaly-template.*?\*\/(?:[ \t]*\r?\n)?/s',
            '<?php',
            $contents,
            1,
        );

        return $stripped ?? $contents;
    }

    private function composeHeader(string $body, string $docblock): string
    {
        if (str_starts_with($body, '<?php')) {
            return '<?php' . "\n" . $docblock . "\n" . substr($body, strlen('<?php'));
        }

        return '<?php' . "\n" . $docblock . "\n?>\n" . $body;
    }

    private function hasViewRuntimeDocblock(string $contents): bool
    {
        return (
            str_contains($contents, '@var \\Kaly\\Tpl\\HtmlView $v')
            || str_contains($contents, '@var ' . HtmlView::class . ' $v')
        );
    }

    /**
     * Split a managed docblock into its variables, their descriptions and the lines
     * it does not understand, which are kept verbatim instead of being dropped.
     *
     * @return array{array<string, string>, array<string, string>, list<string>}
     */
    private function parseDocblock(string $docblock): array
    {
        $vars = [];
        $descriptions = [];
        $otherLines = [];

        foreach (explode("\n", str_replace("\r\n", "\n", $docblock)) as $line) {
            $line = trim((string) preg_replace('#^\s*(?:/\*\*|\*/|\*(?!/))?|\*/\s*$#', '', $line));
            if ($line === '' || $line === self::MARKER) {
                continue;
            }

            // The type is everything before the variable name, so it may contain spaces (array<string, int>).
            if (preg_match('/^@var\s+(.+?)\s+\$([A-Za-z_][A-Za-z0-9_]*)(?:\s+|$)(.*)$/', $line, $match)) {
                $vars[$match[2]] = $match[1];
                if ($match[3] !== '') {
                    $descriptions[$match[2]] = $match[3];
                }
                continue;
            }

            $otherLines[] = $line;
        }

        return [$vars, $descriptions, $otherLines];
    }

    /**
     * @param array<string, string> $existing
     * @param array<string, string> $observed
     * @param array<string, true> $conditional
     * @param array<string, true> $referenced
     * @param array<string, string> $descriptions
     * @return array<string, string>
     */
    private function mergeVariables(
        array $existing,
        array $observed,
        array $conditional,
        array $referenced,
        array $descriptions = [],
    ): array {
        $merged = ['v' => '\\' . HtmlView::class];

        foreach ([...array_keys($existing), ...array_keys($observed)] as $name) {
            if ($name === 'v') {
                continue;
            }

            // Stale shared/global annotations are dropped once the template stops
            // referencing the variable. A line carrying a hand-written description
            // counts as manually authored and is never pruned silently.
            if (
                array_key_exists($name, $conditional)
                && !array_key_exists($name, $referenced)
                && !array_key_exists($name, $descriptions)
            ) {
                continue;
            }

            $merged[$name] = $this->merger->merge($existing[$name] ?? null, $observed[$name] ?? null);
        }

        return $merged;
    }

    /**
     * @param list<string> $roots
     * @return list<string>
     */
    private function normalizeRoots(array $roots): array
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

    private function isAllowed(string $file): bool
    {
        if ($this->allowedRoots === null) {
            return true;
        }

        $real = realpath($file);
        if ($real === false) {
            return false;
        }

        foreach ($this->allowedRoots as $root) {
            $prefix = $root . DIRECTORY_SEPARATOR;
            $matches = DIRECTORY_SEPARATOR === '\\'
                ? strcasecmp(substr($real, 0, strlen($prefix)), $prefix) === 0
                : str_starts_with($real, $prefix);

            if ($matches || strcasecmp($real, $root) === 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, string> $vars
     * @param array<string, string> $descriptions
     * @param list<string> $otherLines
     */
    private function buildDocblock(array $vars, array $descriptions = [], array $otherLines = []): string
    {
        $lines = [
            '/**',
            ' * ' . self::MARKER,
        ];

        foreach ($vars as $name => $type) {
            $description = array_key_exists($name, $descriptions) ? ' ' . $descriptions[$name] : '';
            $lines[] = sprintf(' * @var %s $%s%s', $type, $name, $description);
        }

        foreach ($otherLines as $line) {
            $lines[] = ' * ' . $line;
        }

        $lines[] = ' */';

        return implode("\n", $lines);
    }
}
