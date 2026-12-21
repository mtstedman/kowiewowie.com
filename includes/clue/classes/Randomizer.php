<?php

declare(strict_types=1);

namespace Wowie\Api\Clue;

interface Randomizer
{
    public function shuffle(array $items): array;

    public function rollDie(): int;
}
