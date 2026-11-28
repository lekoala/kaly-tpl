<?php

declare(strict_types=1);

namespace Kaly\Tpl;

use Brick\DateTime\LocalDate;
use Brick\DateTime\LocalDateTime;
use Brick\DateTime\LocalTime;

/**
 * Default formatter using ext-intl when available, with deterministic neutral fallbacks.
 */
final readonly class DefaultValueFormatter implements ValueFormatter
{
    /** ICU locale identifier capacity (ULOC_FULLNAME_CAPACITY). */
    private const MAX_LOCALE_LENGTH = 157;

    /**
     * ICU formatters are expensive to build, so they are reused across calls.
     * Clones share these caches; keys only depend on immutable configuration and call options.
     *
     * @var \ArrayObject<string, \NumberFormatter>
     */
    private \ArrayObject $numberFormatters;

    private TemporalFormatter $temporal;

    public function __construct(
        private string $locale = 'en',
        private string $currency = 'EUR',
        private ?\DateTimeZone $timezone = null,
    ) {
        // ICU accepts almost any string, then fails or silently falls back at first use.
        // Keywords must be `@key=value(;key=value)*`: a bare `@foo` makes ICU constructors fail.
        if (
            strlen($locale) > self::MAX_LOCALE_LENGTH
            || !preg_match(
                '/^[A-Za-z]{2,8}([_-][A-Za-z0-9]{1,8})*(@[A-Za-z0-9]+=[A-Za-z0-9_\/-]+(;[A-Za-z0-9]+=[A-Za-z0-9_\/-]+)*)?$/',
                $locale,
            )
        ) {
            throw new ViewUsageException(sprintf('Invalid locale "%s".', $locale));
        }

        $this->assertCurrency($currency);

        /** @var \ArrayObject<string, \NumberFormatter> $numberFormatters */
        $numberFormatters = new \ArrayObject();

        $this->numberFormatters = $numberFormatters;
        $this->temporal = new TemporalFormatter($locale, $timezone);
    }

    public function date(\DateTimeInterface|LocalDate|string|null $value, string $style = 'medium'): string
    {
        return $this->temporal->date($value, $style);
    }

    public function time(\DateTimeInterface|LocalTime|string|null $value, string $style = 'short'): string
    {
        return $this->temporal->time($value, $style);
    }

    public function datetime(\DateTimeInterface|LocalDateTime|string|null $value, string $style = 'medium'): string
    {
        return $this->temporal->datetime($value, $style);
    }

    public function money(int|float|string|null $amount, ?string $currency = null): string
    {
        $currency ??= $this->currency;
        $this->assertCurrency($currency);

        if ($amount === null || $amount === '') {
            return '';
        }

        $value = $this->numericValue($amount);

        if (class_exists(\NumberFormatter::class)) {
            $formatter = $this->numberFormatter(\NumberFormatter::CURRENCY);
            $result = $formatter->formatCurrency($value, $currency);
            if ($result !== false) {
                return $result;
            }
        }

        return number_format($value, 2, '.', ',') . ' ' . $currency;
    }

    public function number(int|float|string|null $value, int $decimals = 0): string
    {
        if ($value === null || $value === '') {
            return '';
        }

        $this->assertDecimals($decimals);
        $number = $this->numericValue($value);

        if (class_exists(\NumberFormatter::class)) {
            $formatter = $this->numberFormatter(\NumberFormatter::DECIMAL, $decimals);
            $result = $formatter->format($number);
            if ($result !== false) {
                return $result;
            }
        }

        return number_format($number, $decimals, '.', ',');
    }

    public function percent(int|float|string|null $value, int $decimals = 0): string
    {
        if ($value === null || $value === '') {
            return '';
        }

        $this->assertDecimals($decimals);
        $ratio = $this->numericValue($value);

        if (class_exists(\NumberFormatter::class)) {
            $formatter = $this->numberFormatter(\NumberFormatter::PERCENT, $decimals);
            $result = $formatter->format($ratio);
            if ($result !== false) {
                return $result;
            }
        }

        return number_format($ratio * 100, $decimals, '.', ',') . '%';
    }

    public function duration(\DateInterval|int|float|string|null $value, string $style = 'short'): string
    {
        if ($value === null || $value === '') {
            return '';
        }

        $seconds = $value instanceof \DateInterval
            ? DurationFormatter::intervalSeconds($value)
            : $this->numericValue($value);

        return DurationFormatter::render($seconds, $style);
    }

    private function numberFormatter(int $style, ?int $decimals = null): \NumberFormatter
    {
        $key = $style . ':' . ($decimals ?? '');
        $formatter = $this->numberFormatters[$key] ?? null;
        if ($formatter === null) {
            $formatter = new \NumberFormatter($this->locale, $style);
            if ($decimals !== null) {
                $formatter->setAttribute(\NumberFormatter::FRACTION_DIGITS, $decimals);
            }
            $this->numberFormatters[$key] = $formatter;
        }

        return $formatter;
    }

    private function numericValue(int|float|string $value): float
    {
        if (is_string($value) && !is_numeric($value)) {
            throw new ViewUsageException(sprintf('Expected a numeric value, got "%s".', $value));
        }

        $number = (float) $value;
        if (!is_finite($number)) {
            throw new ViewUsageException('Numeric value must be finite.');
        }

        return $number;
    }

    private function assertCurrency(string $currency): void
    {
        if (!preg_match('/^[A-Za-z]{3}$/D', $currency)) {
            throw new ViewUsageException(sprintf('Invalid currency "%s": expected three ASCII letters.', $currency));
        }
    }

    private function assertDecimals(int $decimals): void
    {
        if ($decimals < 0) {
            throw new ViewUsageException('Decimal places cannot be negative.');
        }
    }
}
