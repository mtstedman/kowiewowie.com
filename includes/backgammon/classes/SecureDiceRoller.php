<?php

declare(strict_types=1);

namespace Wowie\Api\Backgammon;

final class SecureDiceRoller implements DiceRoller
{
    public function rollDie(): int
    {
        return random_int(1, 6);
    }
}
