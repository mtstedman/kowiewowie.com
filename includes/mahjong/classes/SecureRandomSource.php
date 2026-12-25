<?php

declare(strict_types=1);

namespace Wowie\Api\Mahjong;

final class SecureRandomSource implements RandomSource
{
    public function int(int $min, int $max): int
    {
        return random_int($min, $max);
    }
}
