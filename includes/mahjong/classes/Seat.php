<?php

declare(strict_types=1);

namespace Wowie\Api\Mahjong;

enum Seat: string
{
    case East = 'east';
    case South = 'south';
    case West = 'west';
    case North = 'north';

    public function next(): Seat
    {
        return match ($this) {
            self::East => self::South,
            self::South => self::West,
            self::West => self::North,
            self::North => self::East,
        };
    }

    public function distanceFrom(Seat $seat): int
    {
        $distance = 0;
        while ($seat !== $this) {
            $seat = $seat->next();
            $distance++;
        }
        return $distance;
    }
}
