# Includes and loops

## Conventional partials

`partial()` and `partials()` are the recommended API for the common case: one template fragment named after the value
it renders.

```php
<?= $v->partial($card, 'card') ?>
<?= $v->partials($cards, 'card') ?>
```

They use three deterministic conventions:

```text
partials/card.phtml        receives $card
partials/card.empty.phtml  optional empty state for partials()
```

There is no approximate lookup, automatic pluralization, class-name deduction or directory cascade. `inc()` and
`each()` remain the explicit primitives when a template does not follow this convention or when advanced options are
needed.

Subdirectories keep the basename as the variable name:

```php
<?= $v->partials($users, 'admin/user') ?>
```

This renders `partials/admin/user.phtml` with `$user`, and `partials/admin/user.empty.phtml` when the collection is
empty and that file exists. Explicit namespaces keep their usual syntax:

```php
<?= $v->partials($users, '@admin/user') ?>
<?= $v->partials($users, 'admin::user') ?>
```

Both render the `partials/user` template in the `admin` namespace. Inside a namespaced template, an unqualified
conventional partial is resolved in that template's namespace, like `inc()` and `each()` (see
[Namespaced paths](namespaces.md#relative-references-inside-namespaced-templates)).

Extra data is passed to every rendered partial:

```php
<?= $v->partials($cards, 'card', data: ['compact' => true]) ?>
```

For `partial()`, `data` cannot repeat the conventional variable. For `partials()`, it cannot repeat that variable,
`key` or `loop`, because the loop sets them for every item.

`key` and `loop` are loop context, not part of the partial convention: `partials()` provides them, while `partial()`
does not. When the same template is shared by both calls, read them defensively (`isset($loop)`, `$key ?? …`) or keep
loop-specific markup in a wrapper. Their generated PHPDoc annotations can likewise remain after a collection render
even though a later direct `partial()` render does not provide them.

The item partial is required when an item must be rendered. Only the `.empty` template is optional: it is resolved
lazily when the collection is empty, and an absent one renders an empty string. `partials()` uses the same generator
lookahead and ordered-template resolution as `each()`.

## Explicit includes

`inc()` renders a partial with an isolated scope:

```php
<?= $v->inc('appointments/card', ['appointment' => $appointment]) ?>
```

The partial receives its explicit data, configured globals, the render `sharedData` and `$v`. It does not see the parent
template's local variables. A partial cannot select a layout.

## Choosing a loop

| When | Use | Scope |
| --- | --- | --- |
| The markup belongs to the current template | Native `foreach` | Current template |
| A single object follows the naming convention | `partial()` | One isolated scope |
| Collection rows follow the naming convention | `partials()` | One isolated scope per item |
| Several pages reuse the whole list | `inc()` with a `foreach` inside | One isolated scope per list |
| A non-conventional row template or advanced loop options are needed | `each()` | One isolated scope per item |

A `<li>` is not a component just because it is inside a loop.

## Inline loops

Kaly Tpl is PHP. When the repeated markup belongs to the current template, use a native `foreach`:

```php
<ul>
<?php foreach ($items as $item): ?>
    <li><?= $v->e($item['label']) ?></li>
<?php endforeach ?>
</ul>
```

## Reusable lists

For a large list used on several pages, put the entire `<ul>` and `foreach` above in `items/list.phtml`.
Each page can then render the list with one include.

```php
<?= $v->inc('items/list', ['items' => $items]) ?>
```

The list has its own scope and output buffer. All rows share that scope, so a local variable set in one
iteration can carry over to the next. Use `partials()` or `each()` when you need an isolated template per row,
loop metadata, empty-template handling or generator lookahead.

## How OPcache affects rendering

Kaly Tpl loads native PHP templates with `require`. [OPcache](https://www.php.net/manual/en/book.opcache.php)
lets PHP reuse the compiled bytecode of a cached `.phtml` file. PHP still executes the template with the current
data on every include. Escaping, formatting, scope isolation and output buffering still run each time.

For example, consider 50 sections with 10 items each. With `each()`, the engine renders 500 item partials.
Moving the loop into a list partial reduces that to 50 list renders. Both approaches still escape all 500 items.

| Rendering strategy | OPcache off | OPcache on |
| --- | ---: | ---: |
| `each()` per section | 9.61 ms | 2.42 ms |
| `foreach` with `inc()` per item | 9.43 ms | 2.24 ms |
| One `inc()` per list, with `foreach` inside | 2.09 ms | 0.74 ms |
| Inline `foreach` in the section | 1.31 ms | 0.56 ms |

These are median warm page renders from one PHP 8.6 CLI run on macOS arm64, with identical HTML across
variants. Run `bench/render.php` from a source checkout to repeat the measurement. It covers composition
and escaping. Database queries, translations and expensive formatters can change the relative gains.

**Check OPcache in the environment that serves the page.** PHP-FPM and CLI can load different configurations.
[CLI has its own switch](https://www.php.net/manual/en/opcache.configuration.php#ini.opcache.enable-cli),
`opcache.enable_cli`, which defaults to off. A CLI timing alone tells you little about a web request.

After rendering a page, set `$absoluteTemplatePath` to the full path of a template it used and check
[OPcache status](https://www.php.net/manual/en/function.opcache-get-status.php) in the same process.

```php
$active = function_exists('opcache_get_status') && (opcache_get_status(false)['opcache_enabled'] ?? false);
$cached = $active && opcache_is_script_cached($absoluteTemplatePath);
```

The first check reports whether the in-memory cache is active. The second checks a specific template
using its absolute path. A newly written file may take a few seconds to enter the cache.

## Loops

`partials()` gives the item template its conventional variable, `key`, and a `Loop` object:

```php
<?= $v->partials($appointments, 'appointment') ?>
```

Inside `partials/appointment.phtml`:

```php
<?php if ($loop->changed('status', $appointment['status'])): ?>
    <h2><?= $v->e($appointment['status']) ?></h2>
<?php endif ?>

<article class="<?= $v->classes($loop->cycle('odd', 'even')) ?>">
    <h3><?= $v->e($appointment['patient']) ?></h3>
    <p><?= $v->datetime($appointment['startsAt']) ?></p>
</article>
```

Use `each()` when the item template path, item variable, empty template or recursion options must be explicit:

```php
<?= $v->each($appointments, 'appointments/card', as: 'appointment') ?>
```

Name the item variable (`as:`) after what it holds. The default name is `item`, which documents a loop partial
as `@var … $item`; a domain name such as `as: 'post'` documents `$post` instead and reads better in the generated
partial header (see [Template PHPDoc DX](phpdoc-dx.md)).

The short form also accepts `empty` (template rendered when the iterable is empty) and `data` (extra data shared by every
item template):

```php
<?= $v->each($cards, 'partials/card', as: 'card', empty: 'partials/empty', data: ['compact' => true]) ?>
```

`data` cannot contain the item variable, `key` or `loop`: `each()` sets them for every item, so they throw instead of
being silently overridden.

## Loop metadata

```php
$loop->index0();
$loop->index();
$loop->key();
$loop->first();
$loop->last();
$loop->hasLength();
$loop->length();
$loop->hasPrevious();
$loop->previous();
$loop->hasNext();
$loop->next();
$loop->odd();
$loop->even();
$loop->cycle('odd', 'even');
$loop->changed('group', $value);
$loop->depth();
```

`last()` works for generators by reading one item ahead. `length()` is available only for countable iterables.

## Recursion

When an item template renders its own children, continue the loop with `$loop->nested()`. It continues the current
recursive loop one level deeper and preserves its maximum depth:

```php
<?php // menu/item.phtml ?>
<?php $children = $item['children'] ?? [] ?>

<?php if ($children !== []): ?>
    <ul class="submenu">
        <?= $v->each($children, 'menu/item', $loop->nested(as: 'item')) ?>
    </ul>
<?php endif ?>
```

Depth is 1-based. The root level has `depth() === 1`, and the default maximum depth is 50. To use a different limit,
configure the root call once; `nested()` propagates it automatically:

```php
<?php use Kaly\Tpl\EachOptions ?>

<?= $v->each(
    $tree,
    'menu/item',
    EachOptions::as('item')->maxDepth(10),
) ?>
```
