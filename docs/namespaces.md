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

The same ordered resolution applies to pages, layouts, partials and `each()` templates, with both `@admin/...` and
`admin::...` syntaxes. Paths are normalized and deduplicated. Prepending or appending an already registered path moves it
to the requested priority instead of duplicating it. Changing the registry invalidates cached resolutions, and calling
`addPath()` always invalidates them even when the same path is registered again. Debug mode resolves templates on every
render so overrides created during development are detected immediately.

Fallback is strictly limited to missing files. If a template exists but resolves outside its root through a symlink, or if
the selected override fails while rendering, the exception is preserved: the engine never silently masks it by rendering
the package template instead.
