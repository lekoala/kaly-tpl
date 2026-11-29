<?php

declare(strict_types=1);

namespace Kaly\Tpl;

use Kaly\Money\MoneyInterface;
use Kaly\Time\CivilDateInterface;
use Kaly\Time\CivilDateTimeInterface;
use Kaly\Time\CivilTimeOfDayInterface;

/**
 * Default formatter using ext-intl when available, with deterministic neutral fallbacks.
 */
final readonly class DefaultValueFormatter implements ValueFormatter
{
    /** ICU locale identifier capacity (ULOC_FULLNAME_CAPACITY). */
    private const MAX_LOCALE_LENGTH = 157;

    /**
     * A double carries 15 significant decimal digits safely. Above that, ICU would
     * display an amount rounded by the float conversion rather than the value given.
     */
    private const MAX_EXACT_DIGITS = 15;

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

    public function date(\DateTimeInterface|CivilDateInterface|string|null $value, string $style = 'medium'): string
    {
        return $this->temporal->date($value, $style);
    }

    public function time(\DateTimeInterface|CivilTimeOfDayInterface|string|null $value, string $style = 'short'): string
    {
        return $this->temporal->time($value, $style);
    }

    public function datetime(
        \DateTimeInterface|CivilDateTimeInterface|string|null $value,
        string $style = 'medium',
    ): string {
        return $this->temporal->datetime($value, $style);
    }

    public function money(MoneyInterface|int|float|string|null $amount, ?string $currency = null): string
    {
        if ($amount instanceof MoneyInterface) {
            return $this->moneyValue($amount, $currency);
        }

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

    /**
     * A money value owns its currency. It is rendered exactly when ext-intl is
     * absent, and within the float range only when it is present.
     */
    private function moneyValue(MoneyInterface $money, ?string $currency): string
    {
        $code = $money->currency();
        if (preg_match('/^[A-Z]{3}$/D', $code) !== 1) {
            throw new ViewUsageException(sprintf(
                'Invalid money currency "%s": expected three uppercase ASCII letters.',
                $code,
            ));
        }

        if ($currency !== null) {
            $this->assertCurrency($currency);
            if (strtoupper($currency) !== $code) {
                throw new ViewUsageException(sprintf(
                    'Currency "%s" does not match the money currency "%s".',
                    $currency,
                    $code,
                ));
            }
        }

        $amount = $money->amount();
        if (!$this->isCanonicalAmount($amount)) {
            throw new ViewUsageException(sprintf(
                'Invalid money amount "%s": expected a canonical decimal in major units.',
                $amount,
            ));
        }

        if (!class_exists(\NumberFormatter::class)) {
            return $amount . ' ' . $code;
        }

        if ($this->significantDigits($amount) > self::MAX_EXACT_DIGITS) {
            throw new ViewUsageException(sprintf(
                'Money amount "%s" exceeds the %d significant digits the formatter displays exactly.',
                $amount,
                self::MAX_EXACT_DIGITS,
            ));
        }

        $formatter = $this->numberFormatter(\NumberFormatter::CURRENCY);
        $result = $formatter->formatCurrency((float) $amount, $code);
        if ($result === false) {
            throw new ViewUsageException(sprintf('Unable to format the money amount "%s".', $amount));
        }

        return $result;
    }

    private function isCanonicalAmount(string $amount): bool
    {
        if ($amount === '-0') {
            return false;
        }

        return preg_match('/^-?(0|[1-9][0-9]*)(\.[0-9]*[1-9])?$/D', $amount) === 1;
    }

    private function significantDigits(string $amount): int
    {
        return strlen(ltrim(str_replace(['-', '.'], '', $amount), '0'));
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
