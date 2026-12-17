# Includes and loops

`inc()` renders a partial with an isolated scope:

```php
<?= $v->inc('appointments/card', ['appointment' => $appointment]) ?>
```

The partial receives its explicit data, configured globals, the render `sharedData` and `$v`. It does not see the parent
template's local variables. A partial cannot select a layout. Inside a namespaced template, an unqualified partial name
is relative to that template's namespace (see
[Namespaced paths](namespaces.md#relative-references-inside-namespaced-templates)).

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
iteration can carry over to the next. Use `each()` when you need an isolated template per row, loop metadata,
recursion, empty-template handling or generator lookahead.

## Loops

With `each()`, the item template receives the configured item variable, `key`, and a `Loop` object.

```php
<?= $v->each($appointments, 'appointments/card', as: 'appointment') ?>
```

Name the item variable (`as:`) after what it holds. The default name is `item`, which documents a loop partial
as `@var … $item`; a domain name such as `as: 'post'` documents `$post` instead and reads better in the generated
partial header (see [Template PHPDoc DX](phpdoc-dx.md)).

Inside `appointments/card.phtml`:

```php
<?php if ($loop->changed('status', $appointment['status'])): ?>
    <h2><?= $v->e($appointment['status']) ?></h2>
<?php endif ?>

<article class="<?= $v->classes($loop->cycle('odd', 'even')) ?>">
    <h3><?= $v->e($appointment['patient']) ?></h3>
    <p><?= $v->datetime($appointment['startsAt']) ?></p>
</article>
```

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


