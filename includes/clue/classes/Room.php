<?php

declare(strict_types=1);

namespace Wowie\Api\Clue;

enum Room: string implements Card
{
    case Kitchen = 'kitchen';
    case Ballroom = 'ballroom';
    case Conservatory = 'conservatory';
    case DiningRoom = 'dining_room';
    case BilliardRoom = 'billiard_room';
    case Library = 'library';
    case Lounge = 'lounge';
    case Hall = 'hall';
    case Study = 'study';

    public function id(): string
    {
        return $this->value;
    }

    public function label(): string
    {
        return match ($this) {
            self::Kitchen => 'Kitchen',
            self::Ballroom => 'Ballroom',
            self::Conservatory => 'Conservatory',
            self::DiningRoom => 'Dining Room',
            self::BilliardRoom => 'Billiard Room',
            self::Library => 'Library',
            self::Lounge => 'Lounge',
            self::Hall => 'Hall',
            self::Study => 'Study',
        };
    }

    public function category(): string
    {
        return 'room';
    }

    public function secretPassage(): ?Room
    {
        return match ($this) {
            self::Study => self::Kitchen,
            self::Kitchen => self::Study,
            self::Lounge => self::Conservatory,
            self::Conservatory => self::Lounge,
            default => null,
        };
    }
}
