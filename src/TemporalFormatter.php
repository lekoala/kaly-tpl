<?php

declare(strict_types=1);

namespace Kaly\Tpl;

use Brick\DateTime\LocalDate;
use Brick\DateTime\LocalDateTime;
use Brick\DateTime\LocalTime;

/**
 * Formats native instants and optional Brick civil values.
 *
 * Civil values are built in UTC and never pass through the configured display
 * timezone, so a date or a wall time is displayed as written.
 *
 * @internal Used by {@see DefaultValueFormatter}; not part of the public API.
 */
final readonly class TemporalFormatter
{
    private const DATE_STYLES = ['short', 'medium', 'long', 'full'];

    private const TIME_FALLBACKS = [
        'medium' => 'H:i:s',
        'long' => 'H:i:s',
        'full' => 'H:i:s',
    ];

    /** @var \ArrayObject<string, \IntlDateFormatter> */
    private \ArrayObject $dateFormatters;

    public function __construct(
        private string $locale,
        private ?\DateTimeZone $timezone,
    ) {
        /** @var \ArrayObject<string, \IntlDateFormatter> $dateFormatters */
        $dateFormatters = new \ArrayObject();

        $this->dateFormatters = $dateFormatters;
    }

    public function date(\DateTimeInterface|LocalDate|string|null $value, string $style = 'medium'): string
    {
        $this->assertDateStyle($style);
        $date = $value instanceof LocalDate
            ? $value->atTime(LocalTime::midnight())->toNativeDateTimeImmutable()
            : $this->dateValue($value);
        if ($date === null) {
            return '';
        }

        return $this->formatDateTime($date, $style, 'none', 'Y-m-d');
    }

    public function time(\DateTimeInterface|LocalTime|string|null $value, string $style = 'short'): string
    {
        $this->assertDateStyle($style);
        $fallback = self::TIME_FALLBACKS[$style] ?? 'H:i';
        $date = $value instanceof LocalTime ? $value->toNativeDateTimeImmutable() : $this->dateValue($value);
        if ($date === null) {
            return '';
        }

        return $this->formatDateTime($date, 'none', $style, $fallback);
    }

    public function datetime(\DateTimeInterface|LocalDateTime|string|null $value, string $style = 'medium'): string
    {
        $this->assertDateStyle($style);
        $date = $value instanceof LocalDateTime ? $value->toNativeDateTimeImmutable() : $this->dateValue($value);
        if ($date === null) {
            return '';
        }

        return $this->formatDateTime($date, $style, 'short', 'Y-m-d H:i');
    }

    private function dateValue(\DateTimeInterface|string|null $value): ?\DateTimeInterface
    {
        if ($value === null || $value === '') {
            return null;
        }

        $date = $value instanceof \DateTimeInterface
            ? \DateTimeImmutable::createFromInterface($value)
            : new \DateTimeImmutable($value, $this->timezone);

        if ($this->timezone === null) {
            return $date;
        }

        return $date->setTimezone($this->timezone);
    }

    private function formatDateTime(
        \DateTimeInterface $date,
        string $dateStyle,
        string $timeStyle,
        string $fallback,
    ): string {
        if (class_exists(\IntlDateFormatter::class)) {
            // dateValue() already applied the configured timezone. ICU only knows
            // region identifiers: offsets (+05:45) and abbreviations (Z, BST, CEST)
            // are pinned to the offset of this instant, keeping the PHP wall time.
            $timezone = new \DateTimeZone($date->format('e'));
            if ($timezone->getLocation() === false) {
                $timezone = new \DateTimeZone($date->format('P'));
            }

            $result = $this->dateFormatter($dateStyle, $timeStyle, $timezone)->format($date);
            if ($result !== false) {
                return $result;
            }
        }

        return $date->format($fallback);
    }

    private function dateFormatter(string $dateStyle, string $timeStyle, \DateTimeZone $timezone): \IntlDateFormatter
    {
        $key = $dateStyle . ':' . $timeStyle . ':' . $timezone->getName();
        $formatter = $this->dateFormatters[$key] ?? null;
        if ($formatter === null) {
            $formatter = new \IntlDateFormatter(
                $this->locale,
                $this->intlStyle($dateStyle),
                $this->intlStyle($timeStyle),
                $timezone,
            );
            $this->dateFormatters[$key] = $formatter;
        }

        return $formatter;
    }

    private function assertDateStyle(string $style): void
    {
        if (!in_array($style, self::DATE_STYLES, true)) {
            throw new ViewUsageException(sprintf('Unknown date style "%s".', $style));
        }
    }

    private function intlStyle(string $style): int
    {
        if (!class_exists(\IntlDateFormatter::class)) {
            return -1;
        }

        return match ($style) {
            'none' => \IntlDateFormatter::NONE,
            'short' => \IntlDateFormatter::SHORT,
            'long' => \IntlDateFormatter::LONG,
            'full' => \IntlDateFormatter::FULL,
            default => \IntlDateFormatter::MEDIUM,
        };
    }
}
