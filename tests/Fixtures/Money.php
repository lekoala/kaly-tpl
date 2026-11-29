<?php

declare(strict_types=1);

namespace Kaly\Tpl\Tests\Fixtures;

use Kaly\Money\MoneyInterface;

final readonly class Money implements MoneyInterface
{
    public function __construct(
        private string $amount,
        private string $currency,
    ) {}

    public function amount(): string
    {
        return $this->amount;
    }

    public function currency(): string
    {
        return $this->currency;
    }
}
