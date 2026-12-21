<?php

declare(strict_types=1);

namespace Wowie\Api\Blokus;

enum Color: string
{
    case Blue = 'blue';
    case Yellow = 'yellow';
    case Red = 'red';
    case Green = 'green';

    /** @return array{int, int} */
    public function corner(): array
    {
        return match ($this) {
            self::Blue => [0, 0],
            self::Yellow => [19, 0],
            self::Red => [19, 19],
            self::Green => [0, 19],
        };
    }

    public function next(): self
    {
        return match ($this) {
            self::Blue => self::Yellow,
            self::Yellow => self::Red,
            self::Red => self::Green,
            self::Green => self::Blue,
        };
    }
}
