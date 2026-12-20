# Formatting

Common display formatting is delegated to an injectable `ValueFormatter`:

```php
<?= $v->date($date) ?>
<?= $v->time($date) ?>
<?= $v->datetime($date) ?>
<?= $v->money($amount, 'EUR') ?>
<?= $v->number($value, decimals: 2) ?>
<?= $v->percent(0.42) ?>
<?= $v->duration(3723) ?>
<?= $v->duration($interval, 'long') ?>
```

`DefaultValueFormatter` uses `IntlDateFormatter` and `NumberFormatter` when `ext-intl` is available. Without `ext-intl`,
it uses deterministic neutral fallbacks (`Y-m-d`, `H:i`, `1,234.50 EUR`, and similar) instead of guessing locale rules.
Invalid numeric strings and non-finite values fail loudly instead of being silently coerced to zero. Date styles are
`short`, `medium`, `long` and `full`; any other style throws.

The default formatter is meant for display, not for exact monetary representation:

- every number goes through a `float`, so very large integers and decimal strings can lose precision
  (with `ext-intl`, `number(PHP_INT_MAX)` renders `9,223,372,036,854,776,000`);
- without `ext-intl`, `money()` always renders two decimals, including for currencies that use none (`1,234.00 JPY`).

Keep exact amounts in the domain and billing code; templates only present them. Inject a dedicated `ValueFormatter` when
exact rendering matters.

Durations are always deterministic and locale-neutral, regardless of `ext-intl`: `duration()` renders a clock-style
`m:ss` or `h:mm:ss` (hours can exceed 24) by default, and a spelled-out `1 h 2 min 3 s` form with the `long` style. It
accepts a number of seconds or a `DateInterval` that resolves to a fixed duration; intervals carrying years or months
without a `days` total are calendar-relative and throw. For richer temporal types that Kaly Tpl does not model
(calendar intervals, zoned date-times), inject an application-level formatter as a global instead of widening
`time()` to `mixed`.
Seconds are rounded to the nearest integer; the rounded absolute value must be below `(float) PHP_INT_MAX`.
Larger values throw, including `PHP_INT_MAX` itself, which rounds up when converted to a float on 64-bit platforms.

A configured timezone is always applied, including when the input string already carries an explicit offset, so a string
and the equivalent `DateTimeInterface` object format identically.

Locale, currency and timezone can be set on the engine:

```php
$view->locale('fr_BE', currency: 'EUR', timezone: 'Europe/Brussels');
```

The locale is validated right away (`fr_BE`, `fr-BE`, `zh_Hant_TW`, `en_US@currency=EUR`…), since ICU accepts almost
any string and would only fail, or silently fall back, at the first render.
The default currency and each `money()` override must contain exactly three ASCII letters (case-insensitive).
This checks the shape of an ISO 4217 code, not membership in a currency registry.

The configured timezone only controls display. Decisions that compare a value to the current time belong to the domain
object or view model, not to the template: see [Time-dependent conditions](recipes.md#time-dependent-conditions).

`locale()` configures the engine default, shared by every render. `render()` can also take a formatter for the current
render only:

```php
$html = (string) $engine->render(
    'emails/appointment',
    ['appointment' => $appointment],
    sharedData: ['i18n' => $translator->withLocale($locale)],
    formatter: $formatters[$locale],
);
```

The whole render — the page, its `inc()` and `each()` partials, its layout chain — uses that formatter, and the engine
keeps its configured default untouched. A nested `render()` resolves its own formatter and never inherits the
surrounding render's, so a shared engine can serve several locales in a row without being cloned or mutated:

```php
$formatters = [
    'fr' => new DefaultValueFormatter('fr_BE', 'EUR', new DateTimeZone('Europe/Brussels')),
    'nl' => new DefaultValueFormatter('nl_BE', 'EUR', new DateTimeZone('Europe/Brussels')),
];

foreach (['fr', 'nl'] as $locale) {
    $html[$locale] = (string) $engine->render('emails/appointment', $data, formatter: $formatters[$locale]);
}
```

Keep the formatter instances around (a map by locale, or a small cache): `DefaultValueFormatter` reuses its ICU
formatters across calls, an advantage a fresh instance per render would lose.

## Civil dates and times

Civil temporal values have no timezone: `2026-11-28` is a date, not an instant. Kaly Tpl recognizes the contracts from
[`lekoala/kaly-contracts`](https://github.com/lekoala/kaly-contracts):

```php
use Kaly\Time\CivilDateInterface;
use Kaly\Time\CivilDateTimeInterface;
use Kaly\Time\CivilTimeOfDayInterface;
```

Any implementation works: an application value object, an adapter around Brick or Carbon, or your own class. The
formatter dispatches on the interface, never on a library type.

```php
$v->date($date);       // CivilDateInterface
$v->time($time);       // CivilTimeOfDayInterface
$v->datetime($moment); // CivilDateTimeInterface
```

The canonical representation is validated: `YYYY-MM-DD`, `HH:MM:SS[.f{1,9}]` and `YYYY-MM-DDTHH:MM:SS[.f{1,9}]`. A
value that returns anything else raises a `ViewUsageException` instead of rendering an ambiguous date. The configured
timezone is never applied to these values: the date or wall time is displayed as written, including a civil day skipped
by a timezone transition. `DateTimeInterface` values keep their current behavior and are converted to the configured
timezone.

A civil time carries no zone, so its `long` and `full` styles render like `medium` instead of appending a timezone. The
default formatter converts a civil value to a native UTC date only for ICU. Custom `ValueFormatter` implementations
declare the same three unions.

## Money

`money()` accepts a native number, a numeric string, or a `Kaly\Money\MoneyInterface` value:

```php
$v->money($invoice->total); // MoneyInterface
$v->money(1234.5, 'EUR');
```

The value's currency is authoritative. An explicit currency may repeat it (`'eur'` matches `'EUR'`) but never contradict
it: a mismatch raises a `ViewUsageException`, and no conversion is ever performed. The amount must be the contract's
canonical decimal: `12.990`, `-0`, `+12` and `1e3` are rejected.

With ext-intl, the display is exact up to 15 significant digits; above that the ICU path would format a float, so the
call is rejected rather than displaying a rounded amount. Rounding a finer amount to the currency's scale is
intentional and follows ICU. Without ext-intl, a `MoneyInterface` renders its canonical amount and code unchanged
(`12.99 EUR`) with no float conversion; native numbers keep their historical two-decimal fallback.

## Custom strategies

Escaping and formatting can be replaced without changing the template API:

```php
$view->escaper(new App\View\AppEscaper());
$view->formatter(new App\View\AppValueFormatter());
```

Both must implement `Kaly\Tpl\Escaper` and `Kaly\Tpl\ValueFormatter` respectively.
