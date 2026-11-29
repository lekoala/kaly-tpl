<?php

declare(strict_types=1);

namespace Kaly\Tpl\Tests\Fixtures;

use Kaly\Time\CivilDateTimeInterface;

final readonly class CivilDateTime implements CivilDateTimeInterface
{
    public function __construct(
        private string $value,
    ) {}

    public function toString(): string
    {
        return $this->value;
    }
}
