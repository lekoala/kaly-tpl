<?php

declare(strict_types=1);

namespace Kaly\Tpl;

use Kaly\Money\MoneyInterface;
use Kaly\Time\CivilDateInterface;
use Kaly\Time\CivilDateTimeInterface;
use Kaly\Time\CivilTimeOfDayInterface;

/**
 * Formats common display values according to project conventions.
 *
 * Formatting is separate from templates so dates, numbers and money do not end up
 * hard-coded as `->format()` and `number_format()` calls in view files.
 *
 * Civil dates and times come from the `Kaly\Time` contracts. They never carry a
 * timezone, so the configured display timezone is not applied to them.
 */
interface ValueFormatter
{
    public function date(\DateTimeInterface|CivilDateInterface|string|null $value, string $style = 'medium'): string;

    public function time(
        \DateTimeInterface|CivilTimeOfDayInterface|string|null $value,
        string $style = 'short',
    ): string;

    public function datetime(
        \DateTimeInterface|CivilDateTimeInterface|string|null $value,
        string $style = 'medium',
    ): string;

    /**
     * Format a monetary amount. A `MoneyInterface` carries its own currency, which
     * an explicit `$currency` argument may repeat but never contradict.
     */
    public function money(MoneyInterface|int|float|string|null $amount, ?string $currency = null): string;

    public function number(int|float|string|null $value, int $decimals = 0): string;

    /**
     * Format a ratio as a percentage. Example: 0.42 => 42%.
     */
    public function percent(int|float|string|null $value, int $decimals = 0): string;

    /**
     * Format a duration in seconds. Example: 3723 => 1:02:03.
     *
     * Durations are locale-neutral by design. `DateInterval` values are accepted when they
     * resolve to a fixed number of seconds; calendar-relative intervals (years or months
     * without a `days` total) are rejected.
     */
    public function duration(\DateInterval|int|float|string|null $value, string $style = 'short'): string;
}
