<?php

declare(strict_types=1);

namespace Kaly\Tpl;

/**
 * Resolves template names (`users/index`, `@admin/users/index`, `admin::users/index`)
 * to files inside their ordered namespace roots.
 *
 * Resolved files are cached by template name, so each() items skip realpath() and
 * is_file(). Missing templates are never cached.
 *
 * @internal Used by ViewEngine.
 */
final class TemplateLocator
{
    /** @var array<string, list<string>> */
    private array $paths = [];

    /** @var array<string, array{string, string}> */
    private array $resolved = [];

    private string $extension;

    public function __construct(string $extension)
    {
        $extension = ltrim(trim($extension), '.');
        if ($extension === '' || strpbrk($extension, "/\\\0") !== false) {
            throw new ViewUsageException(sprintf('Invalid template extension "%s".', $extension));
        }

        $this->extension = $extension;
    }

    /**
     * Replace every registered path for a namespace with one path.
     */
    public function addPath(string $namespace, string $path): void
    {
        $this->paths[$namespace] = [$this->normalizePath($namespace, $path)];
        $this->resolved = [];
    }

    /**
     * Add a path before the existing namespace paths.
     */
    public function prependPath(string $namespace, string $path): void
    {
        $this->insertPath($namespace, $path, prepend: true);
    }

    /**
     * Add a path after the existing namespace paths.
     */
    public function appendPath(string $namespace, string $path): void
    {
        $this->insertPath($namespace, $path, prepend: false);
    }

    private function insertPath(string $namespace, string $path, bool $prepend): void
    {
        $real = $this->normalizePath($namespace, $path);
        $paths = $this->paths[$namespace] ?? [];
        $paths = array_values(array_filter($paths, static fn(string $existing): bool => $existing !== $real));

        if ($prepend) {
            array_unshift($paths, $real);
        } else {
            $paths[] = $real;
        }

        if (($this->paths[$namespace] ?? null) !== $paths) {
            $this->paths[$namespace] = $paths;
            $this->resolved = [];
        }
    }

    private function normalizePath(string $namespace, string $path): string
    {
        if ($namespace !== '' && !preg_match('/^[A-Za-z_][A-Za-z0-9_.-]*$/', $namespace)) {
            throw new ViewUsageException(sprintf('Invalid view namespace "%s".', $namespace));
        }

        $real = realpath($path);
        if ($real === false || !is_dir($real)) {
            throw new ViewUsageException(sprintf('Invalid view path "%s".', $path));
        }

        return rtrim($real, DIRECTORY_SEPARATOR);
    }

    /**
     * @return array{string, string} Resolved file and namespace for relative references.
     *
     * @param bool $fresh bypass the cache, so templates can move during development.
     */
    public function resolve(string $template, bool $fresh = false): array
    {
        if (!$fresh && array_key_exists($template, $this->resolved)) {
            return $this->resolved[$template];
        }

        return $this->resolved[$template] = $this->resolveFile($template);
    }

    /**
     * Resolve a template when present without turning a missing optional file into an error.
     * Invalid names, unknown namespaces and containment failures remain errors.
     */
    public function find(string $template, bool $fresh = false): ?string
    {
        if (!$fresh && array_key_exists($template, $this->resolved)) {
            return $this->resolved[$template][0];
        }

        $resolved = $this->findFile($template)[0];
        if ($resolved !== null && !$fresh) {
            $this->resolved[$template] = $resolved;
        }

        return $resolved[0] ?? null;
    }

    /** @return array{string, string} */
    private function resolveFile(string $template): array
    {
        [$resolved, $files] = $this->findFile($template);
        if ($resolved !== null) {
            return $resolved;
        }

        if (count($files) === 1) {
            throw new \RuntimeException(sprintf('View "%s" not found at "%s".', $template, $files[0]));
        }

        throw new \RuntimeException(sprintf(
            'View "%s" not found in any registered path ("%s").',
            $template,
            implode('", "', $files),
        ));
    }

    /** @return array{array{string, string}|null, list<string>} file and namespace, then every candidate path */
    private function findFile(string $template): array
    {
        [$namespace, $name] = self::splitName($template);
        if (!array_key_exists($namespace, $this->paths)) {
            throw new ViewUsageException(sprintf('Unknown view namespace "%s".', $namespace));
        }

        $name = trim(str_replace('\\', '/', $name), '/');
        $segments = explode('/', $name);
        if ($name === '' || str_contains($name, "\0") || in_array('..', $segments, true)) {
            throw new ViewUsageException(sprintf('Invalid template name "%s".', $template));
        }

        $extension = '.' . $this->extension;
        if (!str_ends_with($name, $extension)) {
            $name .= $extension;
        }

        $files = [];
        foreach ($this->paths[$namespace] as $root) {
            $file = $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $name);
            $files[] = $file;

            $real = realpath($file);
            if ($real === false) {
                continue;
            }

            if (!TemplatePathGuard::isWithinRoot($real, $root)) {
                throw new \RuntimeException(sprintf('View "%s" resolves outside of its namespace.', $template));
            }

            if (!is_file($real)) {
                continue;
            }

            return [[$real, $namespace], $files];
        }

        return [null, $files];
    }

    /**
     * Every registered template root, in registration order.
     *
     * @return list<string>
     */
    public function roots(): array
    {
        $roots = [];
        foreach ($this->paths as $paths) {
            foreach ($paths as $path) {
                if (!in_array($path, $roots, true)) {
                    $roots[] = $path;
                }
            }
        }

        return $roots;
    }

    /**
     * Split both supported namespace syntaxes into namespace and local template name.
     *
     * @internal Kept public for runtime conventions that must not duplicate namespace parsing.
     * @return array{string, string}
     */
    public static function splitName(string $template): array
    {
        if (str_starts_with($template, '@')) {
            $parts = explode('/', substr($template, 1), 2);
            return [$parts[0], $parts[1] ?? ''];
        }

        if (str_contains($template, '::')) {
            $parts = explode('::', $template, 2);
            return [$parts[0], $parts[1]];
        }

        return ['', $template];
    }
}
