<?php

declare(strict_types=1);

namespace Wowie\Api\Clue;

enum Suspect: string implements Card
{
    case Scarlett = 'scarlett';
    case Mustard = 'mustard';
    case White = 'white';
    case Green = 'green';
    case Peacock = 'peacock';
    case Plum = 'plum';

    public function id(): string
    {
        return $this->value;
    }

    public function label(): string
    {
        return match ($this) {
            self::Scarlett => 'Miss Scarlett',
            self::Mustard => 'Colonel Mustard',
            self::White => 'Mrs. White',
            self::Green => 'Mr. Green',
            self::Peacock => 'Mrs. Peacock',
            self::Plum => 'Professor Plum',
        };
    }

    public function category(): string
    {
        return 'suspect';
    }
}
