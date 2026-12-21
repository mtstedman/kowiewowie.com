<?php

declare(strict_types=1);

namespace Wowie\Api\Hearthmere;

enum Terrain: string
{
    case Birch = 'birch';
    case Peat = 'peat';
    case Salt = 'salt';
    case Barley = 'barley';
    case Copper = 'copper';
    case Mere = 'mere';

    public function good(): ?Good
    {
        return $this === self::Mere ? null : Good::from($this->value);
    }
}
