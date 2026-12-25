<?php

declare(strict_types=1);

namespace Wowie\Api\Mahjong;

enum Suit: string
{
    case Dots = 'dots';
    case Bamboo = 'bamboo';
    case Characters = 'characters';
    case Wind = 'wind';
    case Dragon = 'dragon';

    public function isNumbered(): bool
    {
        return $this === self::Dots || $this === self::Bamboo || $this === self::Characters;
    }
}
