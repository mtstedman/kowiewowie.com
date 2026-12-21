<?php

declare(strict_types=1);

namespace Wowie\Api\Hearthmere;

interface Randomizer
{
    public function shuffle(array $items): array;

    public function rollDie(): int;

    public function pick(int $count): int;
}
