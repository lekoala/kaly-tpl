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
 * Ownership inside a managed block belongs to the generator. Hand edits are
 * preserved where the merger recognizes them — a more precise written type, a
 * description, or an unrecognized line — but an undocumented type-only edit is
 * indistinguishable from generated output: it may be widened by a later
 * observation, and for a conditional (shared/global) variable its line may be
 * pruned once the template stops referencing the variable. Full manual control
 * means a standalone docblock without the marker (see the class-level opt-out
 * above); nothing there is ever synchronized.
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
        $this->allowedRoots = $allowedRoots === null ? null : TemplatePathGuard::normalizeRoots($allowedRoots);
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
        if (!$this->isAllowed($file) || !is_readable($file) || !is_writable($file) || !is_writable(dirname($file))) {
            return false;
        }

        try {
            $contents = file_get_contents($file);
        } catch (\ErrorException) {
            // An application error handler may convert the read warning into an
            // exception; an unreadable template is an expected I/O failure here.
            return false;
        }
        if ($contents === false) {
            return false;
        }

        $referenced = TemplateVariableScanner::referencedVariables($contents);
        $conditional = array_fill_keys($conditionalNames, true);
        $vars = $this->variablesFromData($data, $conditional, $referenced);
        $newContents = $this->replaceOrPrepend($contents, $vars, $conditional, $referenced);

        if ($newContents === $contents) {
            return false;
        }

        return $this->writeAtomically($file, $contents, $newContents);
    }

    /**
     * Replace the template without exposing a partially written file: write a
     * temporary file in the same directory, preserve the original permissions,
     * check the destination has not been modified since it was read, then rename
     * over it — atomic on POSIX and on Windows.
     *
     * Concurrent-modification detection is best effort, not a transaction: the
     * check and the rename are not atomic together, so an edit landing exactly
     * between them can still be overwritten. Once the rename succeeds the
     * destination is never touched again — in particular the original contents
     * are never restored over it, because anything written after the rename
     * (e.g. a developer edit) belongs to the developer. Any failure before the
     * rename removes the temporary file and leaves the template untouched.
     *
     * Expected I/O failures also arrive as `\ErrorException` when an application
     * error handler converts warnings to exceptions; only those are caught here,
     * scoped to the filesystem calls, so programming errors still surface.
     */
    private function writeAtomically(string $file, string $original, string $newContents): bool
    {
        $temp = null;

        try {
            $temp = tempnam(dirname($file), '.kaly-tpl-');
            // tempnam() may fall back to the system temporary directory; a
            // cross-directory rename would not be atomic, so refuse it.
            if ($temp === false || realpath(dirname($temp)) !== realpath(dirname($file))) {
                return false;
            }

            if (file_put_contents($temp, $newContents, LOCK_EX) !== strlen($newContents)) {
                return false;
            }

            $perms = fileperms($file);
            if ($perms !== false) {
                chmod($temp, $perms & 0o777);
            }

            if (file_get_contents($file) !== $original || !rename($temp, $file)) {
                return false;
            }
            $temp = null;

            if (function_exists('opcache_invalidate')) {
                opcache_invalidate($file, true);
            }

            return true;
        } catch (\ErrorException) {
            return false;
        } finally {
            if (is_string($temp) && file_exists($temp)) {
                try {
                    unlink($temp);
                } catch (\ErrorException) {
                    // @mago-expect lint:no-empty-catch-clause -- best-effort temp cleanup; the refresh already failed.
                }
            }
        }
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

    private function isAllowed(string $file): bool
    {
        if ($this->allowedRoots === null) {
            return true;
        }

        $root = TemplatePathGuard::matchingRoot($file, $this->allowedRoots);
        if ($root === null) {
            return false;
        }

        // Even under an explicitly permitted broad root, files in a vendored
        // subtree below it are not rewritten. A root that itself points inside
        // `vendor/` is an explicit choice and contains no such segment relative
        // to itself.
        return !TemplatePathGuard::hasVendorSegment(TemplatePathGuard::relativeToRoot($file, $root));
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
