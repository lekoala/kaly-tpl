# Template PHPDoc DX

Templates are native PHP, so PHPDoc gives IDE completion and type navigation without requiring a template-language
plugin. In development, Kaly Tpl can create or update a managed PHPDoc header based on observed render data:

```php
$view
    ->debug(true)
    ->autoDocblock(true);
```

Managed blocks are marked with `@kaly-template`:

```php
<?php

/**
 * @kaly-template
 * @var \Kaly\Tpl\HtmlView $v
 * @var \App\Domain\Appointment $appointment
 */
?>
```

Observed types are accumulated across renders, so a variable seen first as `null` and later as an object becomes
`null|\App\Domain\Appointment` instead of being frozen at `null`. Closures are reflected when possible and become
callable signatures such as `callable(string, array=): string` rather than only `\Closure`.

Written nullable types (`?string`), scalar supertypes (`scalar`, `numeric`, `array-key`), `object`, generics,
parenthesized unions/intersections and callable signatures are preserved when they already cover a runtime observation.
Use fully qualified class names in managed blocks: the merger does not resolve template namespaces or `use` aliases, so
`User` and `\App\Domain\User` remain distinct. Guessing from a short name could hide a genuinely different observed class.

Runtime inference is intentionally a bootstrap, not a schema. Arrays and generators remain `array` and `iterable`; refine
them manually in the managed block when the shape matters:

```php
/**
 * @kaly-template
 * @var \Kaly\Tpl\HtmlView $v
 * @var iterable<string, array{patient: string, startsAt: \DateTimeInterface}> $appointments
 * @var callable(string, array<string,mixed>=): string $url
 */
```

Those refinements are kept by later synchronization passes.

Callable comparison is deliberately structural rather than a complete PHPDoc type engine. Identical signatures and
compatible manual refinements are kept; incompatible observations are accumulated as parenthesized union members such as
`(callable(string): string)|(callable(int): int)`. Parameters are compared by position with arity, optionality and
variadic information; parameter names are not part of the supported subset. Callable syntax outside that subset is treated
as incompatible instead of being guessed. A union of incompatible signatures is accurate but can make invocation analysis
stricter because every possible signature has to be considered; refine it manually if the observations represent distinct
usage paths rather than one overloaded contract.

Closures with by-reference parameters, or `self`/`parent` types that cannot be resolved to a concrete class, fall back to
the broad `callable` type because Mago and PHPStan do not faithfully preserve those forms in callable signatures. Compound
return types are grouped as in `callable(): (string|null)`, and precise callable members are parenthesized when they are
part of a union so both analyzers interpret the intended precedence.

## Existing manual docblocks

Existing manual docblocks without `@kaly-template` are not rewritten. If such a docblock already declares
`@var \Kaly\Tpl\HtmlView $v`, no separate managed block is added because duplicating `$v` makes static analyzers report a
redundant declaration. To migrate that template, add `@kaly-template` to its existing header and keep its precise `@var`
lines there. If a manual docblock does not declare `$v`, a separate managed block is added alongside it.

For explicit control:

```php
$view->docblocks(\Kaly\Tpl\TemplateDocblocker::ensureOnly());
$view->docblocks(\Kaly\Tpl\TemplateDocblocker::syncManaged());
$view->docblocks(null);
```

- `ensureOnly()` creates the managed block when missing but never rewrites an existing one.
- `syncManaged()` keeps it up to date on every debug render.
- `null` disables the feature.

The header is injected inside the existing `<?php` block, before `declare(strict_types=1)`, so strict-types templates stay
executable.
After a rewrite, the template's OPcache entry is invalidated so the next include sees the updated file.

This feature writes to template files and is only run when debug mode is enabled.

## Static analyzer configuration

Mago only scans `.php` files by default. Templates must be opted into source discovery, and vendored sources containing
the referenced types must be included:

```toml
php-version = "8.3.0"

[source]
workspace = "."
paths = ["src", "views"]
includes = [
    "vendor/lekoala/kaly-tpl/src",
    "vendor/lekoala/kaly-contracts/src",
]
extensions = ["php", "phtml"]
```

With that configuration, a docblock is sufficient for Mago 1.62: `Html`, `Stringable` and values returned by `$v` can be
echoed without a `(string)` cast.

PHPStan can also scan templates when its file extensions are configured. It resolves classes through Composer autoload as
usual:

```neon
parameters:
    fileExtensions:
        - php
        - phtml
```

## Development-time synchronization command

The docblock mechanism does not have to run during normal requests. `TemplateDocblocker` is independent from rendering,
and the engine hook can also be used by an application-owned development script that renders representative pages and
discards their output:

```php
<?php
// dev/sync-template-docblocks.php

use Kaly\Tpl\TemplateDocblocker;

require dirname(__DIR__) . '/vendor/autoload.php';

$view = require __DIR__ . '/view.php';
$view
    ->debug(true)
    ->docblocks(TemplateDocblocker::syncManaged());

$url = static fn(string $page, array $params = []): string => '/' . $page;

// Use application factories or fixtures here. The render result is intentionally discarded.
$view->render('pages/show', ['page' => makeFixturePage()], sharedData: ['url' => $url]);
$view->render('pages/empty', sharedData: ['url' => $url]);
```

This keeps writes out of requests while preserving the engine's real scoping rules: globals, shared data, layouts,
`content`, `inc()` data, `each()` items, keys and `Loop` objects are observed exactly as they are passed. The fixture list
is application-specific because a generic command cannot know how to construct domain objects, request capabilities or
routes. Exercise empty states and important variants explicitly: runtime generation only sees rendered branches and
templates.

Generated types may still need manual refinement, especially array shapes and iterable value types. A practical workflow
is therefore:

1. render representative fixtures with `syncManaged()`;
2. refine the generated managed blocks where runtime types are too broad;
3. rerun the development command after changing render data, and review the resulting diff like any other generated file.

Direct writes are also possible without rendering when the effective data is already known:

```php
TemplateDocblocker::syncManaged()->update($file, [
    'page' => makeFixturePage(),
    'url' => $url,
]);
```

Direct writes do not discover the extra variables added by `each()` or layouts, so representative renders are the better
default.
