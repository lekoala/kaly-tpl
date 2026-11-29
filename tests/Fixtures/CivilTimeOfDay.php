<?php

declare(strict_types=1);

namespace Kaly\Tpl\Tests\Fixtures;

use Kaly\Time\CivilTimeOfDayInterface;

final readonly class CivilTimeOfDay implements CivilTimeOfDayInterface
{
    public function __construct(
        private string $value,
    ) {}

    public function toString(): string
    {
        return $this->value;
    }
}
