# Namespaced paths

Additional view roots can be registered explicitly:

```php
$view->addPath('admin', __DIR__ . '/modules/admin/views');
```

Both namespace syntaxes are supported:

```php
echo $view->render('@admin/users/index');
echo $view->render('admin::users/index');
```

Template existence can be checked without rendering:

```php
if ($view->exists('@admin/users/index')) {
    // ...
}
```

Resolved templates are constrained to their registered root, including when symlinks are involved.

## Relative references inside namespaced templates

A template rendered in a namespace resolves its unqualified `layout()`, `inc()`, `partial()`, `partials()` and `each()`
references in that same namespace. The namespace is the one of the template making the call,
not the namespace of the initial page:

| Calling template | Call | Resolution |
| --- | --- | --- |
| `@blog/index` | `inc('post')` or `each($posts, 'post')` | `@blog/post` |
| `@blog/index` | `partial($post, 'post')` or `partials($posts, 'post')` | `@blog/partials/post` |
| `@blog/index` | `layout('layout')` | `@blog/layout` |
| `@blog/index` | `layout('@app/layout')` | `@app/layout` |
| `@app/layout` | `inc('header')` | `@app/header` |
| `index` | `inc('header')` | `header` |

This makes a reusable layout or partial keep references to its own namespace when several
modules use it. There is no fallback to the global namespace for a missing relative reference:
write the namespace explicitly when another namespace is intended. References made by the
global namespace remain global. A nested `render()` starts a new render and never inherits the
namespace of the template that called it. An unqualified `layout:` argument passed to
`render()` is caller input rather than a template reference, so it remains in the global
namespace; write `@blog/layout` there when that is the intended layout.

Because an unqualified reference inside `@blog/...` now belongs to `@blog`, migration of a
reference to an application-wide template needs an explicit namespace. When the global views
directory has no namespace of its own yet, register the same root under one and use it at the
call site:

```php
$view->addPath('app', __DIR__ . '/views');
```

```php
<?= $v->inc('@app/partials/header') ?>
```

This keeps the choice visible in the template instead of relying on the previous global fallback.

## Ordered paths and package overrides

`addPath()` keeps its replacement semantics: calling it again replaces every path already registered for the namespace.
To customize only a few templates shipped by a package, register the package path first and prepend the application path:

```php
$view->addPath('admin', $packageTemplates);
$view->prependPath('admin', $appTemplates);
```

For `@admin/customers/list`, the engine checks the roots in order:

1. `$appTemplates/customers/list.phtml`
2. `$packageTemplates/customers/list.phtml`

The first existing file wins. A missing file simply continues to the next root, so an application can override one package
template without copying the whole namespace. Every other template continues to resolve from the package.

A lower-priority fallback can be added symmetrically:

```php
$view->appendPath('admin', $sharedFallbackTemplates);
```

The same ordered resolution applies to pages, layouts, conventional partials and `each()` templates, with both `@admin/...` and
`admin::...` syntaxes. Paths are normalized and deduplicated. Prepending or appending an already registered path moves it
to the requested priority instead of duplicating it. Changing the registry invalidates cached resolutions, and calling
`addPath()` always invalidates them even when the same path is registered again. Debug mode resolves templates on every
render so overrides created during development are detected immediately.

Fallback is strictly limited to missing files. If a template exists but resolves outside its root through a symlink, or if
the selected override fails while rendering, the exception is preserved: the engine never silently masks it by rendering
the package template instead.
