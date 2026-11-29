<?php

declare(strict_types=1);

namespace Kaly\Tpl;

use Kaly\Time\CivilDateInterface;
use Kaly\Time\CivilDateTimeInterface;
use Kaly\Time\CivilTimeOfDayInterface;

/**
 * Formats native instants and civil values.
 *
 * Civil values are built in UTC and never pass through the configured display
 * timezone, so a date or a wall time is displayed as written. Their canonical
 * representation is validated here: an implementation that returns anything
 * else raises a usage error instead of rendering an ambiguous value.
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

    public function date(\DateTimeInterface|CivilDateInterface|string|null $value, string $style = 'medium'): string
    {
        $this->assertDateStyle($style);
        $date = $value instanceof CivilDateInterface ? $this->civilDate($value->toString()) : $this->dateValue($value);
        if ($date === null) {
            return '';
        }

        return $this->formatDateTime($date, $style, 'none', 'Y-m-d');
    }

    public function time(\DateTimeInterface|CivilTimeOfDayInterface|string|null $value, string $style = 'short'): string
    {
        $this->assertDateStyle($style);
        $fallback = self::TIME_FALLBACKS[$style] ?? 'H:i';

        if ($value instanceof CivilTimeOfDayInterface) {
            // A civil time carries no zone, so the styles that would append one
            // render with the zone-less medium pattern instead.
            $display = $style === 'long' || $style === 'full' ? 'medium' : $style;

            return $this->formatDateTime($this->civilTimeOfDay($value->toString()), 'none', $display, $fallback);
        }

        $date = $this->dateValue($value);
        if ($date === null) {
            return '';
        }

        return $this->formatDateTime($date, 'none', $style, $fallback);
    }

    public function datetime(
        \DateTimeInterface|CivilDateTimeInterface|string|null $value,
        string $style = 'medium',
    ): string {
        $this->assertDateStyle($style);
        $date = $value instanceof CivilDateTimeInterface
            ? $this->civilDateTime($value->toString())
            : $this->dateValue($value);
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

    private function civilDate(string $value): \DateTimeImmutable
    {
        if (preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/D', $value) !== 1 || str_starts_with($value, '0000-')) {
            throw $this->invalidCivil('date', $value, 'YYYY-MM-DD');
        }

        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value, new \DateTimeZone('UTC'));
        if ($date === false || $date->format('Y-m-d') !== $value) {
            throw $this->invalidCivil('date', $value, 'YYYY-MM-DD');
        }

        return $date;
    }

    private function civilTimeOfDay(string $value): \DateTimeImmutable
    {
        $pattern = '/^([0-9]{2}):([0-9]{2}):([0-9]{2})(?:\.([0-9]{0,8}[1-9]))?$/D';
        if (preg_match($pattern, $value, $matches) !== 1) {
            throw $this->invalidCivil('time', $value, 'HH:MM:SS with an optional fraction');
        }

        $hours = (int) $matches[1];
        $minutes = (int) $matches[2];
        $seconds = (int) $matches[3];
        if ($hours > 23 || $minutes > 59 || $seconds > 59) {
            throw $this->invalidCivil('time', $value, 'HH:MM:SS with an optional fraction');
        }

        $fraction = $matches[4] ?? '';
        $microseconds = $fraction === '' ? 0 : (int) str_pad(substr($fraction, 0, 6), 6, '0');

        return (new \DateTimeImmutable('1970-01-01 00:00:00', new \DateTimeZone('UTC')))->setTime(
            $hours,
            $minutes,
            $seconds,
            $microseconds,
        );
    }

    private function civilDateTime(string $value): \DateTimeImmutable
    {
        if (preg_match('/^([0-9]{4}-[0-9]{2}-[0-9]{2})T(.+)$/D', $value, $matches) !== 1) {
            throw $this->invalidCivil('date and time', $value, 'YYYY-MM-DDTHH:MM:SS');
        }

        $date = $this->civilDate($matches[1]);
        $time = $this->civilTimeOfDay($matches[2]);

        return $date->setTime(
            (int) $time->format('H'),
            (int) $time->format('i'),
            (int) $time->format('s'),
            (int) $time->format('u'),
        );
    }

    private function invalidCivil(string $kind, string $value, string $expected): ViewUsageException
    {
        return new ViewUsageException(sprintf('Invalid civil %s "%s": expected %s.', $kind, $value, $expected));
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

            $calendar = $formatter->getCalendarObject();
            if ($calendar instanceof \IntlGregorianCalendar) {
                // A civil date is proleptic Gregorian. ICU's default Gregorian
                // calendar renders days before 1582-10-15 through the Julian one.
                $calendar->setGregorianChange(-PHP_FLOAT_MAX);
                $formatter->setCalendar($calendar);
            }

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
