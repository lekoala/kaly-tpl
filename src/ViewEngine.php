<?php

declare(strict_types=1);

namespace Kaly\Tpl;

/**
 * Native PHP template renderer.
 *
 * It resolves `.phtml` templates, injects the `$v` runtime, isolates partial
 * scopes, and applies layouts/stacks through a shared render context.
 */
final class ViewEngine
{
    private const MAX_LAYOUT_DEPTH = 32;

    /** @var array<string, mixed> */
    private array $globals = [];

    /** @var list<array-key> Only the most recent validated keys, never their values. */
    private array $lastValidatedNames = [];

    private TemplateLocator $locator;
    private bool $debug = false;
    private ?TemplateDocblocker $docblocker = null;

    /**
     * When true, `autoDocblock()` was enabled without explicit roots: the permitted
     * roots are then the engine's currently registered paths (minus vendor paths),
     * recomputed on every render so later `addPath()` calls are honoured.
     */
    private bool $docblockRootsAreDynamic = false;
    private Escaper $escaper;
    private ValueFormatter $formatter;
    private bool $customFormatter = false;

    public function __construct(string $viewsPath, string $extension = 'phtml')
    {
        $this->locator = new TemplateLocator($extension);
        $this->addPath('', $viewsPath);
        $this->escaper = new DefaultEscaper();
        $this->formatter = new DefaultValueFormatter();
    }

    public function __clone()
    {
        // A clone (e.g. per theme or per request) must not share registered view paths.
        $this->locator = clone $this->locator;
    }

    public function debug(bool $enabled = true): self
    {
        $this->debug = $enabled;
        return $this;
    }

    /**
     * Enable (or disable) managed template PHPDoc generation.
     *
     * This is the only switch needed: enabling it is an explicit opt-in to rewriting
     * template sources, so it does not silently depend on `debug()`. Debug mode
     * alone does not identify a writable local development environment (and is not
     * required here); keep it for fresh template resolution.
     *
     * By default only templates under this engine's registered paths are rewritten,
     * and registered paths inside a `vendor/` directory are excluded so vendor
     * templates are never modified unless explicitly permitted. Pass
     * `$allowedRoots` to permit an exact set of roots instead (an empty list
     * permits none; it still counts as enabled, just never writes).
     *
     * @param list<string>|null $allowedRoots
     */
    public function autoDocblock(bool $enabled = true, ?array $allowedRoots = null): self
    {
        if (!$enabled) {
            $this->docblocker = null;
            $this->docblockRootsAreDynamic = false;
            return $this;
        }

        if ($allowedRoots === null) {
            $this->docblocker = TemplateDocblocker::syncManaged();
            $this->docblockRootsAreDynamic = true;
        } else {
            $this->docblocker = TemplateDocblocker::syncManaged(allowedRoots: $allowedRoots);
            $this->docblockRootsAreDynamic = false;
        }

        return $this;
    }

    public function docblocks(?TemplateDocblocker $docblocker): self
    {
        $this->docblocker = $docblocker;
        $this->docblockRootsAreDynamic = false;
        return $this;
    }

    public function escaper(Escaper $escaper): self
    {
        $this->escaper = $escaper;
        return $this;
    }

    public function formatter(ValueFormatter $formatter): self
    {
        $this->formatter = $formatter;
        $this->customFormatter = true;
        return $this;
    }

    public function locale(string $locale, string $currency = 'EUR', string|\DateTimeZone|null $timezone = null): self
    {
        if ($this->customFormatter) {
            throw new ViewLogicException(
                'locale() would replace the custom formatter: call it before formatter(), or configure the custom formatter.',
            );
        }

        $this->formatter = new DefaultValueFormatter(
            locale: $locale,
            currency: $currency,
            timezone: is_string($timezone) ? new \DateTimeZone($timezone) : $timezone,
        );

        return $this;
    }

    /**
     * Replace every registered path for a namespace with one path.
     */
    public function addPath(string $namespace, string $path): self
    {
        $this->locator->addPath($namespace, $path);
        return $this;
    }

    /**
     * Add a namespace path before the existing ones, for application overrides.
     */
    public function prependPath(string $namespace, string $path): self
    {
        $this->locator->prependPath($namespace, $path);
        return $this;
    }

    /**
     * Add a namespace path after the existing ones, for lower-priority fallbacks.
     */
    public function appendPath(string $namespace, string $path): self
    {
        $this->locator->appendPath($namespace, $path);
        return $this;
    }

    public function addGlobal(string $name, mixed $value): self
    {
        $this->assertDataName($name);
        $this->assertAvailableDataName($name);

        $this->globals[$name] = $value;
        return $this;
    }

    public function exists(string $template): bool
    {
        try {
            $this->resolve($template);
            return true;
        } catch (\InvalidArgumentException|\RuntimeException) {
            return false;
        }
    }

    /**
     * @internal Called by TemplateRuntime for optional conventional templates.
     *
     * Unlike exists(), containment failures are preserved instead of being treated as absence.
     */
    public function resolveIfExists(string $template): ?string
    {
        return $this->locator->find($template, fresh: $this->debug);
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $layoutData
     * @param array<string, mixed> $sharedData
     */
    public function render(
        string $template,
        array $data = [],
        ?string $layout = null,
        array $layoutData = [],
        array $sharedData = [],
        ?ValueFormatter $formatter = null,
    ): Html {
        $context = null;

        try {
            $this->assertDataNames($sharedData);

            // One formatter for the whole render: the page, its partials and its
            // layout chain all see the same one. A nested render() resolves its
            // own and never inherits the surrounding render's.
            $formatter ??= $this->formatter;

            $context = new RenderContext($sharedData);
            $context->assertNoSharedCollision($this->globals, 'Shared render data conflicts with globals');
            if ($layout !== null) {
                $context->setLayout($layout, $layoutData);
            }

            $content = $this->renderTemplate($template, $data, $context, allowLayout: true, formatter: $formatter);
            $context->setBlock('content', $content);

            /** @var array<string, true> $seenLayouts */
            $seenLayouts = [];
            $layoutDepth = 0;

            while (($nextLayout = $context->consumeLayout()) !== null) {
                $layoutDepth++;
                if ($layoutDepth > self::MAX_LAYOUT_DEPTH) {
                    throw new ViewLogicException(sprintf(
                        'Maximum layout depth of %d exceeded.',
                        self::MAX_LAYOUT_DEPTH,
                    ));
                }
                if (array_key_exists($nextLayout, $seenLayouts)) {
                    throw new ViewLogicException(sprintf('Circular layout chain detected at "%s".', $nextLayout));
                }
                $seenLayouts[$nextLayout] = true;

                $content = $this->renderTemplate(
                    $nextLayout,
                    [...$context->consumeLayoutData(), 'content' => $content],
                    $context,
                    allowLayout: true,
                    formatter: $formatter,
                );
                $context->setBlock('content', $content);
            }

            $context->assertClosed();

            return $content;
        } catch (\Throwable $exception) {
            throw ViewException::wrap($exception, $context?->failureStack($exception) ?? []);
        }
    }

    /**
     * @internal Called by TemplateRuntime for isolated includes.
     *
     * @param array<string, mixed> $data
     */
    public function renderPartial(
        string $template,
        array $data,
        RenderContext $context,
        ?ValueFormatter $formatter = null,
    ): Html {
        return $this->renderTemplate($template, $data, $context, allowLayout: false, formatter: $formatter);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function renderTemplate(
        string $template,
        array $data,
        RenderContext $context,
        bool $allowLayout,
        ?ValueFormatter $formatter = null,
    ): Html {
        [$file, $namespace] = $this->resolve($template);
        $runtime = new TemplateRuntime(
            $this,
            $context,
            $this->escaper,
            $formatter ?? $this->formatter,
            $allowLayout,
            $namespace,
        );

        /** @param array<string, mixed> $__kalyData */
        $render = static function (
            string $__kalyFile,
            array $__kalyData,
            RenderContext $__kalyContext,
            RenderContext $__kalySnapshot,
            int $__kalyBufferLevel,
        ): Html {
            if (!ob_start()) {
                throw new \RuntimeException('Unable to start the template output buffer.');
            }

            try {
                extract($__kalyData, EXTR_SKIP);
                require $__kalyFile;

                $__kalyContext->assertSameCaptures($__kalySnapshot);
                if (ob_get_level() !== ($__kalyBufferLevel + 1)) {
                    throw new ViewLogicException('Template changed the output buffer stack unexpectedly.');
                }

                $__kalyOutput = ob_get_clean();
                if ($__kalyOutput === false) {
                    throw new ViewLogicException('Template output buffer is not available.');
                }

                return new Html($__kalyOutput);
            } catch (\Throwable $__kalyException) {
                while (ob_get_level() > $__kalyBufferLevel) {
                    if (!ob_end_clean()) {
                        break;
                    }
                }
                $__kalyContext->restore($__kalySnapshot);
                throw $__kalyException;
            }
        };

        $context->enterTemplate($template);

        try {
            // Collecting explicit names is docblock-only work: when managed
            // docblocks are disabled (the production default) rendering pays
            // nothing beyond the null check below.
            $explicitNames = $this->docblocker === null ? [] : array_map(strval(...), array_keys($data));
            $data = $this->prepareData($data, $runtime, $context);

            if ($this->docblocker !== null) {
                $this->updateDocblock($file, $data, $explicitNames, $context);
            }

            $snapshot = clone $context;
            $bufferLevel = ob_get_level();

            return $render($file, $data, $context, $snapshot, $bufferLevel);
        } catch (\Throwable $exception) {
            $context->recordFailure($exception);
            throw $exception;
        } finally {
            $context->leaveTemplate();
        }
    }

    /**
     * Refresh the managed docblock for one template, if any.
     *
     * The docblocker reports expected I/O failures (unreadable, read-only,
     * unwritable, concurrently modified) by returning false, so no exception
     * handling is needed here — unexpected programming errors must surface, not
     * be hidden behind a catch-all.
     *
     * @param array<string, mixed> $data prepared render data
     * @param list<string> $explicitNames names passed explicitly for this template
     *                                    (page data, layout data, `each()`/`inc()` data)
     */
    private function updateDocblock(string $file, array $data, array $explicitNames, RenderContext $context): void
    {
        assert($this->docblocker !== null);

        if ($this->docblockRootsAreDynamic && !$this->isInDynamicRoot($file)) {
            return;
        }

        // Globals and shared data are documented only when the template references
        // them; explicitly passed variables are always documented. Explicit data
        // wins over a global of the same name, so it is never conditional.
        $conditional = array_values(array_diff([
            ...array_keys($this->globals),
            ...array_keys($context->sharedData()),
        ], $explicitNames));

        $this->docblocker->update($file, $data, array_map(strval(...), $conditional));
    }

    /**
     * Whether the resolved file may be rewritten under the dynamic default roots:
     * inside a registered root, where neither the matched root nor the file's path
     * relative to it passes through a `vendor/` segment. Checking the resolved
     * file (not just its root) also covers vendor subtrees below a broad
     * application root.
     */
    private function isInDynamicRoot(string $file): bool
    {
        $root = TemplatePathGuard::matchingRoot($file, $this->locator->roots());
        if ($root === null || TemplatePathGuard::hasVendorSegment($root)) {
            return false;
        }

        return !TemplatePathGuard::hasVendorSegment(TemplatePathGuard::relativeToRoot($file, $root));
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function prepareData(array $data, TemplateRuntime $runtime, RenderContext $context): array
    {
        // Globals and shared data are validated once, by addGlobal() and render().
        $this->assertDataNames($data);

        $context->assertNoSharedCollision($data, 'Template data conflicts with shared render data', withChain: true);

        return [
            ...$this->globals,
            ...$data,
            ...$context->sharedData(),
            'v' => $runtime,
        ];
    }

    /** @param array<array-key, mixed> $data */
    private function assertDataNames(array $data): void
    {
        $names = array_keys($data);
        // Consecutive each() items usually have identical variable names.
        if ($names === $this->lastValidatedNames) {
            return;
        }

        foreach ($names as $name) {
            $name = (string) $name;
            $this->assertDataName($name);
            $this->assertAvailableDataName($name);
        }

        $this->lastValidatedNames = $names;
    }

    private function assertDataName(string $name): void
    {
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $name)) {
            throw new ViewUsageException(sprintf('Invalid template variable name "%s".', $name));
        }
    }

    private function assertAvailableDataName(string $name): void
    {
        if ($name === 'v' || str_starts_with($name, '__kaly')) {
            throw new ViewUsageException(sprintf('"$%s" is reserved by the view engine.', $name));
        }
    }

    /** @return array{string, string} */
    private function resolve(string $template): array
    {
        // Debug mode always hits the filesystem, so templates can move during development.
        return $this->locator->resolve($template, fresh: $this->debug);
    }
}
