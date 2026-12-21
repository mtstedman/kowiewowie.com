<?php

declare(strict_types=1);

namespace Wowie\Api\Backgammon;

interface DiceRoller
{
    public function rollDie(): int;
}
