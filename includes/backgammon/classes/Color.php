<?php

declare(strict_types=1);

namespace Wowie\Api\Backgammon;

enum Color: string
{
    case White = 'white';
    case Black = 'black';

    public function opponent(): self
    {
        return $this === self::White ? self::Black : self::White;
    }

    public function direction(): int
    {
        return $this === self::White ? -1 : 1;
    }

    /** @return list<int> */
    public function home(): array
    {
        return $this === self::White ? [1, 2, 3, 4, 5, 6] : [19, 20, 21, 22, 23, 24];
    }

    public function entryPoint(int $die): int
    {
        return $this === self::White ? 25 - $die : $die;
    }

    public function distanceToOff(int $point): int
    {
        return $this === self::White ? $point : 25 - $point;
    }
}
