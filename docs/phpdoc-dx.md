# Template PHPDoc DX

Templates are native PHP, so PHPDoc gives IDE completion and type navigation without requiring a template-language
plugin. In development, Kaly Tpl can create or update a managed PHPDoc header based on observed render data:

```php
$view->autoDocblock();
```

`autoDocblock()` is the only switch needed. Enabling managed docblocks is an explicit opt-in to rewriting template
sources, so it deliberately does **not** also require `debug()`: the two settings answer different questions
(fresh template resolution vs. writing generated headers), and requiring both made `autoDocblock()` fail silently.
Conversely, `debug()` alone enables nothing here — debug mode does not by itself mean "this process may rewrite
source files". Disable generation with `autoDocblock(false)` or `docblocks(null)`; keep `debug()` for template
freshness.

Only templates under roots the engine may write are ever touched:

- By default, the permitted roots are the paths registered on the engine (`__construct`, `addPath()`,
  `prependPath()`, `appendPath()`), recomputed per render. The check runs on the **resolved file**, not just its
  root: a registered root inside `vendor/`, and any `vendor/` segment in the file's path relative to its root
  (e.g. a vendored subtree below a broad application root), are excluded — vendor templates are never rewritten
  unless you explicitly permit them.
- Pass explicit roots to permit an exact set instead: `$view->autoDocblock(allowedRoots: [$viewsDir])`. An empty
  list permits nothing (generation stays enabled but writes nothing), which is the safe posture for production.
  Explicit roots follow the same longest-match, resolved-file rule: a broad root still excludes its `vendor/`
  subtrees, while a root pointing inside `vendor/` is an explicit choice and permits its own templates.
- Read-only or unwritable files are skipped quietly: a docblock refresh never breaks an otherwise valid render.
  Writes resolve symlinks first, then replace the target atomically (temporary file in the same directory, renamed
  over it). Permission bits, owner and group are preserved where the platform exposes them; when they cannot be
  preserved, the rewrite is skipped. If the file was modified concurrently since it was read, the refresh is
  abandoned instead of overwriting the concurrent edit — this check is best effort, not a transactional guarantee.
  Once the rename has happened the file is never restored over, so later edits are always the developer's.
  When managed docblocks are disabled, rendering does no docblock work at all.

Because the default roots come from the engine instance itself, an application that builds its own `ViewEngine`
(the documented way to point it at a module `templates/` directory) gets the same behaviour as the default
renderer, with no second switch to discover. Calling `autoDocblock()` after registering paths is not required:
the roots are resolved when each template renders.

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

Written nullable types (`?string`), scalar supertypes (`scalar`, `numeric`, `array-key`), `object`, generics, array
shapes, parenthesized unions/intersections and callable signatures are preserved when they already cover a runtime
observation.
Use fully qualified class names in managed blocks: the merger does not resolve template namespaces or `use` aliases, so
`User` and `\App\Domain\User` remain distinct. Guessing from a short name could hide a genuinely different observed class.

Runtime inference is intentionally a bootstrap, not a schema. Common homogeneous collections are inferred from
*every* inspected element — never from the first element alone. Small string-keyed arrays are usually records in
template data, so up to 8 fields with identifier-like keys keep their exact keys in a one-level shape; larger
arrays, numeric/mixed keys and non-identifier keys fall back to the generic collection forms:

```php
/** @var list<\App\Domain\Post> $posts */
/** @var array{title: string, count: int, active: bool} $card */
/** @var array<string, \App\Domain\Post> $postsBySlug */
/** @var list<string> $tags */
```

Lists are distinguished from associative arrays (`array_is_list`, string/int key types, and mixed keys falling
back to `array<array-key, …>`). Inference runs on every render while generation is enabled and inspects *every*
element — ordinary paginated collections are the common case, and the full scan is cheap (measured: ~0.2 ms for
5,000 objects, ~3 ms for 20,000 strings, with object types inferred once per distinct class). Two observations
stay distinct in the merger:

- An **empty** array carries no element information: it never erases or confirms a previously inferred or
  written precise type — `list<Post>` survives a render with `$posts = []` unchanged.
- A **heterogeneous** collection (more than 4 distinct element types) reports unknown elements. Unknown elements
  must not silently confirm an earlier refined type: the variable becomes `array<array-key, mixed>`, persisted
  as such — never collapsed to bare `array`, which would lose the distinction and let a later homogeneous
  render narrow it back to a refined form (non-collection union members such as `null` are kept; a written
  plain `iterable` already covers the observation).

A list is not an arbitrary integer-keyed array in the merger either: `list<T>` does not cover an observed
`array<int, T>`, while a written `int` key (including `T[]`) does cover a sequential list observation. Nested
collections stay shallow (`list<array>`).

Refine shapes manually in the managed block when the shape matters. Shape comparison stays deliberately small:
keys, optionality and field types are compared, while unsupported shape syntax is treated as incompatible instead
of guessed. A required written key must be observed, optional keys may be absent, and a closed shape is not
confirmed when extra keys are observed; end the shape with `...` when additional keys are explicitly allowed.
Generic collection observations cannot confirm a shape because their keys have already been erased, while a written
generic such as `array<string, int|string>` still covers a fully observed compatible shape:

```php
/**
 * @kaly-template
 * @var \Kaly\Tpl\HtmlView $v
 * @var array{patient: string, startsAt: \DateTimeInterface, ...} $appointment
 * @var iterable<string, array{patient: string, startsAt: \DateTimeInterface}> $appointments
 * @var callable(string, array<string,mixed>=): string $url
 */
```

## Observation is not a contract

Managed PHPDocs describe observed template inputs; they cannot establish the complete contract of every future
invocation. These concepts stay distinct:

- **Observed types accumulate.** A variable seen as `string` in one render and `null` in another becomes
  `string|null`; a variable seen once keeps that type even if a later render omits it.
- **Absence is not nullability.** A variable that is absent from a render is not rewritten to `type|null`. If a
  layout parameter is optional, make the default explicit where it belongs — pass a default from the controller
  or layout data, or read it defensively in the template (`$title ?? 'Default'`). Reading an absent variable
  without `??` emits PHP's `Undefined variable` warning. Whether that warning interrupts rendering depends on the
  application's error handler; PHP's default handler does not convert it to an exception, so it is not a validation
  mechanism.
- **No cross-render database.** Observations live only in the managed docblock itself. There is no observation
  store and no template schema to keep in sync.
- **Analyzers cannot see absence either.** With `@var string $title` in the header, an analyzer may flag a
  defensive `$title ?? 'Default'` as redundant. That is the known cost of representing observed types only:
  prefer passing the default explicitly, accept the hint, or refine the line manually if optionality is part of
  the template's real contract.

Treat the generated header as a development aid that improves over time as representative renders exercise the
template — not as the template's contract.

## Shared and global variables stay quiet until used

Globals (`addGlobal()`) and per-render `sharedData` (where frameworks pass request capabilities such as URLs,
translators or CSRF helpers) would otherwise document every capability in every template, including against
unused ones. Instead:

- `$v` is always documented: it is the discovery surface of the template engine.
- Variables passed explicitly for a template — page data, layout data, include data and loop items — are
  always documented. This includes the conventional variable passed by `partial()` or `partials()`.
- Shared and global variables are documented only when the template source actually references them, detected
  with the PHP tokenizer (`T_VARIABLE` tokens in PHP code, not comments, single-quoted strings, or the docblock
  header itself). When a template stops referencing one, its stale annotation is removed on the next sync —
  unless the line carries a hand-written description, in which case it is treated as manually authored and kept.
- Runtime availability is unchanged: filtering only affects the generated header, never what a template can use.

The complete list of capabilities an application provides remains discoverable where it is registered
(`addGlobal()` calls and the `sharedData` passed to `render()`), not in every template header.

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
`@var \Kaly\Tpl\HtmlView $v`, that is an explicit opt-out: no managed block is added either, because duplicating
`$v` makes static analyzers report a redundant declaration. To migrate that template, add `@kaly-template` to
its existing header and keep its precise `@var` lines there. If a manual docblock does not declare `$v`, a
separate managed block is added alongside it.

Inside a managed block, `@var` lines are owned by the generator. Hand edits survive where the merger recognizes
them — a more precise written type, a description on the line, or a line it does not parse — but there is a
documented limitation: an undocumented type-only edit is indistinguishable from generated output. It may be
widened by a later incompatible observation, and for a shared/global variable its line may be pruned once the
template stops referencing the variable (a description on the line protects it, as described above).
For full manual control, keep a standalone docblock without the marker — or with the `$v` opt-out — which is
never synchronized.

For explicit control:

```php
$view->docblocks(\Kaly\Tpl\TemplateDocblocker::ensureOnly());
$view->docblocks(\Kaly\Tpl\TemplateDocblocker::syncManaged());
$view->docblocks(null);
```

- `ensureOnly()` creates the managed block when missing but never rewrites an existing one.
- `syncManaged()` keeps it up to date on every render while generation is enabled.
- `null` disables the feature.

Both factories accept the same optional `allowedRoots:` list as `autoDocblock()`; without it, a docblocker used
directly is unrestricted (see the `TemplateDocblocker` constructor).

The header is injected inside the existing `<?php` block, before `declare(strict_types=1)`, so strict-types templates stay
executable.
After a rewrite, the template's OPcache entry is invalidated so the next include sees the updated file.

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

With that configuration, a docblock is sufficient for Mago 1.62 and later: `Html`, `Stringable` and values returned by
`$v` can be echoed without a `(string)` cast.

For the optional escaped-output lint rule and a complete Mago worker configuration, use
[`lekoala/kaly-mago`](https://github.com/lekoala/kaly-mago). It is a development-time analyzer integration, not a runtime
dependency of kaly-tpl.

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
$view->docblocks(TemplateDocblocker::syncManaged());

$url = static fn(string $page, array $params = []): string => '/' . $page;

// Use application factories or fixtures here. The render result is intentionally discarded.
$view->render('pages/show', ['page' => makeFixturePage()], sharedData: ['url' => $url]);
$view->render('pages/empty', sharedData: ['url' => $url]);
```

This keeps writes out of requests while preserving the engine's real scoping rules: globals, shared data, layouts,
`content`, include data, loop items, keys and `Loop` objects are observed exactly as they are passed. The fixture list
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

Direct writes do not discover the extra variables added by `each()`, `partials()` or layouts, so representative renders
are the better default.
