<?php

declare(strict_types=1);

namespace Kaly\Tpl\Tests\Fixtures;

use Kaly\Time\CivilDateInterface;

final readonly class CivilDate implements CivilDateInterface
{
    public function __construct(
        private string $value,
    ) {}

    public function toString(): string
    {
        return $this->value;
    }
}
