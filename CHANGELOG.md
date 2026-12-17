# Changelog

## Unreleased

### Changed

- The engine now caches each template's namespace alongside its resolved file path, avoiding repeated
  parsing of template names when rendering the same partial in a loop.

## 0.8.0

### Added

- Conventional partial rendering: `$v->partial($card, 'card')` renders `partials/card` with `$card`, and
  `$v->partials($cards, 'card')` repeats it with `key` and `loop` metadata. Subdirectories use their basename as the
  variable name, explicit namespaces are preserved, extra `data:` is supported, and the optional `partials/card.empty`
  template is resolved only when the collection is empty. Missing item partials still raise an error when needed, while
  generators, ordered template overrides and managed PHPDoc generation behave as they do for `each()`.
- Managed template PHPDocs: `ViewEngine::autoDocblock()` no longer requires `debug()` — enabling generation is the
  explicit opt-in to rewriting template sources, and it works on an engine the application builds itself.
  Generation is restricted by default to the engine's registered template roots, checked against the resolved
  file (vendor roots and vendored subtrees below a broad root are excluded), can be pinned with
  `autoDocblock(allowedRoots: …)`, and read-only templates are skipped without breaking rendering. Rewrites resolve
  symlinks first, then replace the target atomically (same-directory temporary file renamed over it), preserving
  permission bits, owner and group where the platform exposes them. A template modified concurrently since it was
  read is left alone (best effort, not transactional), and a successful rename is never rolled back over later edits.
- Collection inference for managed docblocks: homogeneous lists and associative arrays are inferred as
  `list<T>`, `array<string, T>` or `array<int, T>` from every element, while small string-keyed records keep
  their exact keys in one-level array shapes. Empty arrays carry no information and never erase refined types,
  while heterogeneous collections (more than 4 distinct element types) report unknown elements
  (`array<array-key, mixed>`, persisted as such) instead of silently confirming a refined type or narrowing back
  to one on a later homogeneous render. Written array shapes are compared on keys, optionality and field types —
  not merely on a union of all field values — and callable members in collection unions keep the correct precedence.
- Shared and global variables are documented in managed headers only when the template source references them
  (PHP-tokenizer detection), and stale annotations are pruned when a template stops using them. Explicit render
  data and `$v` are always documented.

### Changed

- Reuse variable name validation for consecutive templates with identical keys and skip shared data
  collision checks when either set of variables is empty.
- **Breaking:** a template rendered in a namespace now resolves its unqualified `layout()`, `inc()` and `each()`
  references in that template's own namespace: `@blog/index` resolves `post` as `@blog/post`, and a reusable
  `@app/layout` resolves `header` as `@app/header`. Explicit `@app/...` and `app::...` references are unchanged,
  references made by global templates remain global, and nested `render()` calls start a fresh resolution context.
  Missing relative templates no longer fall back to a same-named global template. An unqualified `layout:` argument
  passed to `render()` is caller input and remains global.
- Dev dependency: Mago `^1.65`.

### Docs

- Composer archives ship `docs/` again, so the distributed package carries the usage documentation it references.
- The includes-and-loops guide compares inline loops, list partials and item partials, explains how OPcache affects
  native template rendering, and links the repeatable `bench/render.php` benchmark available in source checkouts.
- The namespace guide documents the migration path for templates that relied on the former global fallback, and the
  PHPDoc guide links the optional `lekoala/kaly-mago` analyzer integration.

## 0.7.0

### Added

- Ordered template paths per namespace. `ViewEngine::prependPath()` registers high-priority application overrides and
  `ViewEngine::appendPath()` registers lower-priority fallbacks, while `addPath()` keeps replacing the namespace paths.
  Resolution uses the first existing file in order for pages, layouts, partials and `each()` templates. Registering an
  already known path with `prependPath()` or `appendPath()` moves it to that priority without duplicating it.

### Fixed

- Template fallback applies only to missing files. A resolved path outside its namespace root, including a symlinked
  directory, raises the containment exception instead of falling through to another root, and rendering failures in an
  override are never masked by the package template.

## 0.6.2

### Added

- Managed template docblocks infer reflected closure signatures such as `callable(string, array=): string` instead of
  only `\Closure`. Previously generated broad `callable` or `\Closure` entries, including nullable and parenthesized
  forms, are replaced by the reflected signature, while precise written callable contracts are preserved. Incompatible
  observed callable signatures accumulate as parenthesized union members rather than discarding earlier observations.
- Compound callable return types are grouped (`callable(): (string|null)`), while closures using by-reference parameters
  or unresolvable `self`/`parent` types conservatively fall back to broad `callable`.

### Docs

- Documented Mago and PHPStan configuration for `.phtml` templates, migration of manual template docblocks to managed
  blocks, and an application-owned development command that synchronizes docblocks outside normal requests.

## 0.6.1

### Fixed

- Civil dates before 1582-10-15 are formatted in the proleptic Gregorian calendar. ICU
  otherwise renders them through the historical Julian calendar, showing `1500-01-01` as
  `23 December 1499` and `1582-10-04` as `24 September 1582`.

## 0.6.0

### Added

- **Monetary values through `Kaly\Money\MoneyInterface`.** `$v->money()` accepts an object exposing the contract's
  canonical amount and uppercase currency code. The value's currency is authoritative; an explicit currency may repeat
  it but never contradict it, and no conversion is performed. Malformed amounts and currencies raise a
  `ViewUsageException`. With ext-intl the display is exact up to 15 significant digits and larger amounts are rejected
  instead of being rounded by the float conversion; without ext-intl the canonical amount is rendered unchanged.

### Changed

- **Breaking for custom implementations:** `date()`, `time()`, `datetime()` and `money()` now take the
  `Kaly\Time` and `Kaly\Money` interfaces instead of the Brick types. The civil signatures keep the same canonical
  representations, so an application adapter implements `CivilDateInterface`, `CivilTimeOfDayInterface`,
  `CivilDateTimeInterface` or `MoneyInterface`.
- **Breaking:** the package now requires `lekoala/kaly-contracts ^1.2`. It is its first runtime dependency; Brick,
  Carbon and Tokei remain possible implementations, not requirements.
- Civil values are validated against their canonical representation before formatting. `long` and `full` civil times
  no longer append a timezone.

### Docs

- "Civil dates and times" rewritten for the contracts; new "Money" section.

## 0.5.1

### Fixed

- The optional-dependency test detects a missing `brick/date-time` when Composer uses an optimized classmap.
  No runtime change.

## 0.5.0

### Added

- **Optional civil date and time formatting.** `$v->date()`, `$v->time()` and `$v->datetime()` accept
  `Brick\DateTime\LocalDate`, `LocalTime` and `LocalDateTime` when [`brick/date-time`](https://github.com/brick/date-time)
  is installed. Civil values are displayed as written: the configured timezone is never applied to them. Native
  `DateTimeInterface` values and strings keep their existing timezone behavior.

### Changed

- **Breaking for custom implementations:** `ValueFormatter` and `HtmlView` widen the `date()`, `time()` and `datetime()`
  parameter unions to accept the optional Brick types. Implementations must widen the same signatures, or use `mixed`
  when they do not install Brick.
- Mago `^1.61`; CI also runs PHP 8.6.

### Docs

- New "Civil dates and times" section in `docs/formatting.md`.

## 0.4.0

### Added

- **Per-render formatter.** `ViewEngine::render()` accepts `formatter:` for the current render only: the page, its
  `inc()` and `each()` partials and its layout chain all use that formatter, while the engine keeps its configured
  default. A nested `render()` resolves its own formatter, so a shared engine can serve several locales in a row
  without being cloned or mutated. Keep `DefaultValueFormatter` instances per locale to retain the ICU formatter
  caches across renders.

### Docs

- The `Ui::avatar()` recipe applies the URL policy and escapes the avatar URL before building the image tag.

## 0.3.1

### Fixed

- Currency codes are validated as exactly three ASCII letters in the default formatter and `money()` overrides.
- Very large `srcset` width descriptors are compared without integer truncation.
- Durations outside the representable integer seconds range throw instead of overflowing.
- Managed PHPDoc merging preserves nullable types, scalar supertypes, `object` and parenthesized unions/intersections.
- Template docblock rewrites invalidate OPcache immediately.

### Docs

- Clarified complete `srcset` validation before URL filtering, CSS validation limits and PHPDoc class-name resolution.

## 0.3.0

### Added

- Engine exceptions: `ViewUsageException` (an `\InvalidArgumentException`) and `ViewLogicException` (a
  `\LogicException`), both implementing the `ExceptionInterface` marker, like `ViewException`.

### Changed

- **Breaking:** a string default passed to `$v->block($name, $default)` is now escaped. Pass `$v->html(...)` for markup.
- **Breaking:** `ViewException` now wraps every application exception, whatever its class (`\DomainException`,
  HTTP exceptions, …). Only engine exceptions pass through unwrapped. Use `getPrevious()` to get the original.
- **Breaking:** `start('content')` throws: the engine manages the `content` block and would overwrite the capture.
- **Breaking:** `locale()` throws after `formatter()` instead of silently replacing the custom formatter.
- ext-intl number and date formatters are reused across calls, about 15 to 20 times faster in formatted lists.
- Resolved template files are cached per engine (except in debug mode), about twice as fast for `each()` on Windows.
- `each()` data can no longer contain the item variable, `key` or `loop` (previously silently overridden).
- `attrs()` applies the URL policy to `srcset`, `imagesrcset` (strict candidate parser, commas allowed in URLs) and
  `ping` (HTTP(S) only). Refused URLs are dropped, the attribute is omitted when none is left, and invalid `srcset`
  syntax throws.
- Managed template docblocks keep written types (`array<string, int|string>`), never degrade them with a less precise
  inferred type, and keep lines and descriptions they do not parse.
- Unknown date styles throw instead of falling back to `medium`.
- Invalid locales are rejected by `locale()` / `DefaultValueFormatter` instead of failing at first render.
- `ext-intl` is listed in `suggest`.
- Dev dependencies: removed `composer/ca-bundle`, PHPStan `^2.3`, Mago `^1.48`.
- CI also runs the tests without ext-intl and with the lowest dependencies.

### Fixed

- A recursive include now throws a `ViewLogicException` after 256 nested templates, instead of exhausting memory.

## 0.2.1

### Fixed

- Date, time and datetime formatting accepts fixed-offset timezones such as
  `+00:00`, `+05:45` and `-03:30` with ext-intl, both on input dates and as the
  configured display timezone, preserving the offset instead of raising an exception.
- Abbreviated timezones keep PHP's wall time with ext-intl. ISO strings ending in
  `Z` and abbreviations such as `CEST` or `PDT` no longer raise an `IntlException`,
  and ambiguous ones such as `BST` (British Summer Time for PHP, Bangladesh for ICU)
  no longer shift the displayed time.

## 0.2.0

### Added

- **Render-scoped shared data.** `ViewEngine::render()` accepts `sharedData:` for values that must be available to the
  root template, its layouts, its includes and its `each()` templates without becoming mutable engine globals. Shared
  data never leaks between renders, including after a failed render.
- **`duration()` formatting.** `$v->duration()` formats seconds or a fixed-length `DateInterval` as `1:02:03` (`short`)
  or `1 h 2 min 3 s` (`long`). Output is locale-neutral by design; calendar-relative intervals are rejected.

### Changed

- **Shared data cannot be shadowed.** A name present in `sharedData` cannot also be a global, nor be redefined by any
  template of the same render: root `$data`, `inc()` / `layout()` data, the layout `content`, or the `each()` item,
  `key` and `loop` variables. Collisions throw an `\InvalidArgumentException` naming the variables and the template
  chain. Locals still override globals, as before.
- **Breaking for custom implementations:** `ValueFormatter` and `HtmlView` gained a `duration()` method.
- Globals and shared data are validated once (by `addGlobal()` and `render()`) instead of once per rendered template.
- `ViewEngine::renderPartial()` is now marked `@internal`; it is not a consumer API.

### Fixed

- **Reentrant rendering.** The template and failure stacks are now held by the per-render context, so a nested or
  interleaved `render()` on the same engine can no longer corrupt another render's template chain.
- An earlier recipe implied that render `$data` propagated to partials and layouts. It never did: render `$data` is local
  to the root template. Use `sharedData:` for render-wide values.

### Docs

- New "Inline loops" section: prefer a native `foreach` for markup that belongs to the current template, and `each()` when
  the item is naturally its own template.
- Scope table for globals, render data, shared data, include data and layout data.
