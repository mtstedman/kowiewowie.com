<?php

declare(strict_types=1);

namespace Wowie\Api\Mahjong;

interface RandomSource
{
    public function int(int $min, int $max): int;
}
