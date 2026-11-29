<?php

declare(strict_types=1);

namespace Kaly\Tpl\Tests;

use Kaly\Tpl\DefaultValueFormatter;
use Kaly\Tpl\Tests\Fixtures\Money;
use Kaly\Tpl\ViewUsageException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MoneyFormattingTest extends TestCase
{
    public function testMoneyValueOwnsItsCurrency(): void
    {
        $formatter = new DefaultValueFormatter('en_US');
        $money = new Money('12.99', 'EUR');

        $rendered = $formatter->money($money);
        $this->assertStringContainsString('12.99', $rendered);
        $this->assertSame($rendered, $formatter->money($money, 'EUR'));
        $this->assertSame($rendered, $formatter->money($money, 'eur'));
    }

    public function testMoneyValueRejectsAContradictingCurrency(): void
    {
        $this->expectException(ViewUsageException::class);
        $this->expectExceptionMessage('does not match');

        (new DefaultValueFormatter())->money(new Money('12.99', 'EUR'), 'USD');
    }

    /** @return iterable<string, array{string}> */
    public static function malformedMoneyAmounts(): iterable
    {
        yield 'trailing zero' => ['12.990'];
        yield 'leading zero' => ['00.10'];
        yield 'negative zero' => ['-0'];
        yield 'plus sign' => ['+12.99'];
        yield 'exponent' => ['1e3'];
        yield 'grouping' => ['1,234.99'];
        yield 'empty' => [''];
    }

    #[DataProvider('malformedMoneyAmounts')]
    public function testMoneyValueRejectsMalformedAmounts(string $amount): void
    {
        $this->expectException(ViewUsageException::class);
        $this->expectExceptionMessage('Invalid money amount');

        (new DefaultValueFormatter())->money(new Money($amount, 'EUR'));
    }

    /** @return iterable<string, array{string}> */
    public static function malformedMoneyCurrencies(): iterable
    {
        yield 'lowercase' => ['eur'];
        yield 'too long' => ['EURO'];
        yield 'digits' => ['123'];
        yield 'empty' => [''];
    }

    #[DataProvider('malformedMoneyCurrencies')]
    public function testMoneyValueRejectsMalformedCurrencies(string $currency): void
    {
        $this->expectException(ViewUsageException::class);
        $this->expectExceptionMessage('Invalid money currency');

        (new DefaultValueFormatter())->money(new Money('12.99', $currency));
    }

    public function testMoneyValueHandlesZeroNegativeAndCurrencyScales(): void
    {
        $formatter = new DefaultValueFormatter('en_US');

        $this->assertStringContainsString('0', $formatter->money(new Money('0', 'EUR')));
        $this->assertStringContainsString('150.25', $formatter->money(new Money('-150.25', 'USD')));

        if (!class_exists(\NumberFormatter::class)) {
            $this->assertSame('1234 JPY', $formatter->money(new Money('1234', 'JPY')));
            $this->assertSame('1.234 BHD', $formatter->money(new Money('1.234', 'BHD')));

            return;
        }

        $this->assertSame('¥1,234', $formatter->money(new Money('1234', 'JPY')));

        $dinars = $formatter->money(new Money('1.234', 'BHD'));
        $this->assertStringContainsString('1.234', $dinars);
        $this->assertStringContainsString('BHD', $dinars);
    }

    public function testMoneyValueFormatsFifteenSignificantDigitsExactly(): void
    {
        if (!class_exists(\NumberFormatter::class)) {
            $this->markTestSkipped('ext-intl is required for the float-based path.');
        }

        $formatter = new DefaultValueFormatter('en_US');

        $this->assertSame('€9,999,999,999,999.99', $formatter->money(new Money('9999999999999.99', 'EUR')));
        $this->assertSame('¥999,999,999,999,999', $formatter->money(new Money('999999999999999', 'JPY')));
    }

    public function testMoneyValueRejectsAmountsBeyondTheExactFloatRange(): void
    {
        if (!class_exists(\NumberFormatter::class)) {
            $this->markTestSkipped('ext-intl is required for the float-based path.');
        }

        $this->expectException(ViewUsageException::class);
        $this->expectExceptionMessage('significant digits');

        (new DefaultValueFormatter('en_US'))->money(new Money('70368744177664.01', 'EUR'));
    }
}
