# Kaly Tpl

[![Latest Version](https://img.shields.io/packagist/v/lekoala/kaly-tpl)](https://packagist.org/packages/lekoala/kaly-tpl) [![Total Downloads](https://img.shields.io/packagist/dt/lekoala/kaly-tpl)](https://packagist.org/packages/lekoala/kaly-tpl) [![License](https://img.shields.io/packagist/l/lekoala/kaly-tpl)](https://packagist.org/packages/lekoala/kaly-tpl) [![PHP Version Require](https://img.shields.io/packagist/php-v/lekoala/kaly-tpl)](https://packagist.org/packages/lekoala/kaly-tpl)

> Lightweight native PHP templates for PHP 8.3+

Kaly Tpl stays close to PHP while adding the small amount of structure usually missing from raw includes:

- native `.phtml` templates with isolated scopes;
- one typed `$v` runtime instead of global helper functions;
- explicit escaping for HTML, attributes, URLs, JSON and attribute bags;
- layouts, blocks and stacks, with explicit layout data;
- namespaced template paths, with namespace-relative layouts and includes plus ordered per-file overrides and fallbacks;
- conventional `partial()` and `partials()` with optional per-type empty states, plus explicit `inc()` and `each()` primitives with useful loop metadata;
- injectable escaping and value formatting;
- native IDE completion without a template-language plugin, with optional development-time PHPDoc generation;
- template include chains attached to render failures.

There is no template language, parser or compiler. Beyond Kaly's shared contracts, Kaly Tpl has no runtime dependency.
It is intended for **trusted application views**. It is not a sandbox and must not be used to execute user-authored
templates.

## Installation

```bash
composer require lekoala/kaly-tpl
```

Kaly Tpl has no external runtime dependency beyond
[`lekoala/kaly-contracts`](https://github.com/lekoala/kaly-contracts). Civil dates, times and monetary amounts are
formatted through the `Kaly\Time` and `Kaly\Money` interfaces, so any implementation works: an application value object,
a Brick or Carbon adapter, or your own class. See [formatting](docs/formatting.md).

## Quick start

```php
use Kaly\Tpl\ViewEngine;

$view = (new ViewEngine(__DIR__ . '/views'))
    ->locale('fr_BE', currency: 'EUR', timezone: 'Europe/Brussels')
    ->addGlobal('appName', 'My App');

echo $view->render(
    'appointments/index',
    ['appointments' => $appointments],
    layout: 'layouts/app',
);
```

Templates use `.phtml` by default:

```text
views/
  layouts/app.phtml
  appointments/index.phtml
  partials/appointment.phtml
  partials/appointment.empty.phtml
```

A different extension can be configured when constructing the engine:

```php
$view = new ViewEngine(__DIR__ . '/views', extension: 'php');
```

## Template runtime

Every template receives a reserved `$v` variable implementing `Kaly\Tpl\HtmlView`:

```php
<h1><?= $v->e($title) ?></h1>

<article<?= $v->attrs(['class' => ['card', 'active' => $active]]) ?>>
    <?= $v->datetime($appointment->startsAt) ?>
    <?= $v->money($appointment->amount) ?>
</article>

<?= $v->partial($appointment, 'appointment') ?>
<?= $v->partials($appointments, 'appointment') ?>
```

`partial()` renders `partials/appointment.phtml` with `$appointment`; `partials()` repeats it for a collection and uses
`partials/appointment.empty.phtml` only when the collection is empty. The empty template is optional. `inc()` and `each()`
remain the explicit primitives for non-conventional paths, shared empty templates and advanced loop options.

`$v` and the internal `__kaly*` prefix are reserved and cannot be supplied through render data or globals. Includes are
isolated: a partial receives only its explicit data, configured globals, the render `sharedData` and `$v`, never arbitrary
parent locals. Pass `sharedData:` to `render()` for request capabilities that the whole render (page, includes and
layouts) should see.

## Documentation

- [Templates and runtime](docs/templates.md) — `$v`, isolated scopes, reserved names, engine options.
- [Escaping](docs/escaping.md) — `e`, `attr`, `url`, `json`, `attrs`, and how to compose them safely.
- [Formatting](docs/formatting.md) — dates, numbers, money, and custom escaper/formatter strategies.
- [Includes and loops](docs/includes-and-loops.md) — loop strategies, OPcache, metadata and recursion.
- [Layouts, blocks and stacks](docs/layouts.md) — layout selection, passing data to layouts, captures.
- [Namespaced paths](docs/namespaces.md) — multiple view roots and existence checks.
- [Errors](docs/errors.md) — the template include chain exposed by `ViewException`.
- [Template PHPDoc DX](docs/phpdoc-dx.md) — development-time managed docblocks.
- [Kaly Mago](https://github.com/lekoala/kaly-mago) — optional Mago setup and escaped-output lint for templates.
- [Recipes](docs/recipes.md) — typed application helpers, time-dependent conditions, component/slot patterns, engine lifetime.

## Development

The project follows the same quality baseline as the other Kaly packages:

```bash
composer test
```

This runs PHPUnit, PHPStan at max level with bleeding edge enabled, Mago linting and Mago format checks.

Individual commands are also available:

```bash
composer phpunit
composer phpstan
composer mago:lint
composer mago:format
composer fmt
composer demo
```

CI tests PHP 8.3, 8.4, 8.5 and 8.6. Tagged releases automatically create a GitHub release.

## License

MIT.
