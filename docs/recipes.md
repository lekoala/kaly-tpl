# Recipes

## Typed application helpers

There is no global helper registry and no need to extend `$v`. Inject a small, typed service object and call it from
templates:

```php
final class Ui
{
    public function __construct(
        private AvatarGenerator $avatars,
        private Escaper $escaper,
    ) {}

    public function avatar(User $user, int $size = 32): Html
    {
        return new Html(sprintf(
            '<img src="%s" alt="">',
            $this->escaper->url($this->avatars->url($user, $size)),
        ));
    }
}

$view->addGlobal('ui', new Ui($avatars, new DefaultEscaper()));
```

```php
<?= $ui->avatar($user) ?>
```

Because `$ui` is a real object, the IDE completes `avatar()` and its argument types. This is preferable to growing `$v`
or introducing a function registry: it keeps `$v` as the small, stable rendering contract and lets the application own
its helpers. Globals are shared by every template, so use them for services, not request data.

`Html` trusts its markup, so a helper building markup from dynamic values must escape them itself. Here `url()` applies
the URL policy and escapes the avatar URL for the quoted `src` attribute. A helper can insert the result of
`$v->attrs([...])` directly into the opening tag, where those attributes are already escaped for that context.

## Time-dependent conditions

Comparing a value to the current time is a domain rule, not presentation: whether an invoice is overdue must not
depend on the display timezone configured with `locale()` or on the wall clock of the machine rendering the page.
Give the object (or its view model) an injected clock and let the template call the result:

```php
final class Invoice
{
    public function __construct(
        private \DateTimeImmutable $dueAt,
        private \Psr\Clock\ClockInterface $clock,
    ) {}

    public function isOverdue(): bool
    {
        return $this->dueAt < $this->clock->now();
    }
}
```

```php
<?php if ($invoice->isOverdue()): ?>
    <p class="badge badge-danger">Overdue</p>
<?php endif; ?>
```

Tests inject a fixed PSR-20 clock, so the condition is deterministic without freezing system time. The same applies
to filtering: compare orders against a clock-provided date before rendering and pass the resulting collection,
instead of evaluating the current time inside the template.

The template-facing API deliberately has no `now()` or `today()` helpers: templates only present the data they
receive. For purely presentational needs (a form's default date, a "generated on" label), pass the prepared date as
data or expose a small typed service as a global, as shown in [Typed application helpers](#typed-application-helpers).

## Components with captures

`start()` / `end()` cover simple "slot" needs without a dedicated component API. Define a component template that reads a
captured block and renders its shell:

```php
<?php // components/modal.phtml ?>
<div class="modal" role="dialog">
    <h2><?= $v->e($title) ?></h2>
    <div class="modal-body"><?= $v->block('body') ?></div>
</div>
```

```php
<?php // in a page ?>
<?php $v->start('body') ?>
    <p><?= $v->e($message) ?></p>
<?php $v->end() ?>

<?= $v->inc('components/modal', ['title' => 'Confirm']) ?>
```

The shell reuses the captured block, while the page keeps full control of the body markup. This stays inside the existing
primitives (`start()`, `block()`, `inc()`) and avoids a second, overlapping component abstraction.

Blocks are not scoped to a component: they live in the render context, shared by the page, its partials and its layouts.

- Block names are shared across the whole render.
- The last definition of a block replaces the previous one. A second modal that does not capture its own `body` renders
  the body of the first one.
- The recipe therefore fits a component rendered once per page, not a component reused with independent slots. For
  repeated instances, use one block name per instance or pass the markup to `inc()` as `Html` data.
- `content` is reserved: the engine writes it after the page and after each layout, so `start('content')` throws.

## Engine lifetime and globals

The engine is mutable: `addGlobal()`, path registration, `locale()`, `escaper()` and `formatter()` change instance state. In a
long-lived worker (RoadRunner, Swoole, FrankenPHP, …) a shared engine would therefore leak per-request values between
requests.

Keep globals to services and application constants, and pass request data to `render()`:

```php
$view->addGlobal('appName', 'My App');     // stable
$view->addGlobal('router', $router);       // service

$view->render(
    'dashboard',
    ['account' => $account],               // page-local
    sharedData: ['url' => $url],           // whole render
);
```

Render data is scoped to the rendered template only: it is not inherited by its includes or layouts. Use the
`sharedData` argument for request capabilities that every template of a render should see (URL generators, the current
locale, CSRF, ...). Shared data is available in the page, its includes, its `each()` templates and its layouts, and is
never stored on the engine. See [Templates and runtime](templates.md#passing-data). This avoids carrying a user or
session through mutable engine state.
