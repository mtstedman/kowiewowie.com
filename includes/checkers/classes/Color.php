<?php

declare(strict_types=1);

namespace Wowie\Api\Checkers;

enum Color: string
{
    case Black = 'black';
    case Red = 'red';

    public function opponent(): self
    {
        return $this === self::Black ? self::Red : self::Black;
    }

    public function forward(): int
    {
        return $this === self::Black ? 1 : -1;
    }

    public function crownRank(): int
    {
        return $this === self::Black ? 8 : 1;
    }
}
