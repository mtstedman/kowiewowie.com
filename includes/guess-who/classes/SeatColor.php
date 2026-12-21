<?php

declare(strict_types=1);

namespace Wowie\Api\GuessWho;

enum SeatColor: string
{
    case Red = 'red';
    case Blue = 'blue';

    public function opponent(): self
    {
        return $this === self::Red ? self::Blue : self::Red;
    }
}
