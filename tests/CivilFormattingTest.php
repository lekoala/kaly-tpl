<?php

declare(strict_types=1);

namespace Kaly\Tpl\Tests;

use Kaly\Tpl\DefaultValueFormatter;
use Kaly\Tpl\Tests\Fixtures\CivilDate;
use Kaly\Tpl\Tests\Fixtures\CivilDateTime;
use Kaly\Tpl\Tests\Fixtures\CivilTimeOfDay;
use Kaly\Tpl\ViewUsageException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CivilFormattingTest extends TestCase
{
    public function testCivilValuesIgnoreTheConfiguredTimezone(): void
    {
        $date = new CivilDate('2026-11-28');
        $time = new CivilTimeOfDay('23:30:00');
        $dateTime = new CivilDateTime('2026-11-28T14:30:00');

        $dates = [];
        $times = [];
        $dateTimes = [];
        foreach (['Europe/Brussels', 'Pacific/Auckland', 'America/New_York'] as $timezone) {
            $formatter = new DefaultValueFormatter('en_GB', timezone: new \DateTimeZone($timezone));
            $dates[] = $formatter->date($date, 'long');
            $times[] = $formatter->time($time);
            $dateTimes[] = $formatter->datetime($dateTime);
        }

        $this->assertCount(1, array_unique($dates));
        $this->assertStringContainsString('28', $dates[0]);
        $this->assertStringContainsString('2026', $dates[0]);

        $this->assertCount(1, array_unique($times));
        $this->assertSame('23:30', $times[0]);

        $this->assertCount(1, array_unique($dateTimes));
        $this->assertStringContainsString('2026', $dateTimes[0]);
        $this->assertStringContainsString('14:30', $dateTimes[0]);
    }

    public function testCivilDatesKeepSkippedCalendarDays(): void
    {
        // Samoa skipped 2011-12-30 locally; a civil date is still that date.
        $date = new CivilDate('2011-12-30');
        $apia = new DefaultValueFormatter('en_GB', timezone: new \DateTimeZone('Pacific/Apia'));
        $utc = new DefaultValueFormatter('en_GB', timezone: new \DateTimeZone('UTC'));

        $this->assertSame($utc->date($date, 'long'), $apia->date($date, 'long'));
        $this->assertStringContainsString('2011', $apia->date($date, 'long'));
    }

    public function testCivilDatesUseTheLocaleMonthNames(): void
    {
        if (!class_exists(\IntlDateFormatter::class)) {
            $this->markTestSkipped('ext-intl is required for locale month names.');
        }

        $date = new CivilDate('2026-11-28');

        $this->assertStringContainsString('novembre', (new DefaultValueFormatter('fr_BE'))->date($date, 'long'));
        $this->assertStringContainsString('november', (new DefaultValueFormatter('nl_BE'))->date($date, 'long'));
        $this->assertStringContainsString('November', (new DefaultValueFormatter('en_GB'))->date($date, 'long'));
    }

    public function testCivilDatesUseTheProlepticGregorianCalendar(): void
    {
        if (!class_exists(\IntlDateFormatter::class)) {
            $this->markTestSkipped('ext-intl is required for locale month names.');
        }

        $formatter = new DefaultValueFormatter('en_GB');

        $this->assertSame('1 January 1500', $formatter->date(new CivilDate('1500-01-01'), 'long'));
        $this->assertSame('4 October 1582', $formatter->date(new CivilDate('1582-10-04'), 'long'));
        $this->assertSame('1 January 1', $formatter->date(new CivilDate('0001-01-01'), 'long'));
        $this->assertSame('28 November 2026', $formatter->date(new CivilDate('2026-11-28'), 'long'));
    }

    public function testCivilTimesNeverShowATimezoneInLongStyles(): void
    {
        if (!class_exists(\IntlDateFormatter::class)) {
            $this->markTestSkipped('ext-intl is required for locale time styles.');
        }

        $formatter = new DefaultValueFormatter('en_GB', timezone: new \DateTimeZone('America/New_York'));
        $time = new CivilTimeOfDay('14:30:45');

        $this->assertSame('14:30:45', $formatter->time($time, 'medium'));
        $this->assertSame('14:30:45', $formatter->time($time, 'long'));
        $this->assertSame('14:30:45', $formatter->time($time, 'full'));
    }

    /** @return iterable<string, array{string, object}> */
    public static function malformedCivilValues(): iterable
    {
        yield 'zero year' => ['date', new CivilDate('0000-01-01')];
        yield 'impossible day' => ['date', new CivilDate('2026-02-31')];
        yield 'unpadded date' => ['date', new CivilDate('2026-1-01')];
        yield 'hour 24' => ['time', new CivilTimeOfDay('24:00:00')];
        yield 'minute 60' => ['time', new CivilTimeOfDay('14:60:00')];
        yield 'missing seconds' => ['time', new CivilTimeOfDay('14:30')];
        yield 'trailing fraction zero' => ['time', new CivilTimeOfDay('14:30:00.0')];
        yield 'space separator' => ['datetime', new CivilDateTime('2026-11-28 14:30:00')];
        yield 'missing seconds datetime' => ['datetime', new CivilDateTime('2026-11-28T14:30')];
        yield 'offset' => ['datetime', new CivilDateTime('2026-11-28T14:30:00+01:00')];
    }

    #[DataProvider('malformedCivilValues')]
    public function testMalformedCivilValuesAreRejected(string $method, object $value): void
    {
        $this->expectException(ViewUsageException::class);
        $this->expectExceptionMessage('Invalid civil');

        (new DefaultValueFormatter())->$method($value);
    }

    public function testCivilFractionalSecondsAreAcceptedAndNotDisplayed(): void
    {
        $formatter = new DefaultValueFormatter('en_GB');

        $this->assertSame('14:30:45', $formatter->time(new CivilTimeOfDay('14:30:45.123456789'), 'medium'));

        $dateTime = $formatter->datetime(new CivilDateTime('2026-11-28T14:30:45.5'));
        $this->assertStringContainsString('2026', $dateTime);
        $this->assertStringContainsString('14:30', $dateTime);
    }
}
