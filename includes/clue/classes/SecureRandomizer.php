<?php

declare(strict_types=1);

namespace Wowie\Api\Clue;

final class SecureRandomizer implements Randomizer
{
    public function shuffle(array $items): array
    {
        $shuffled = array_values($items);
        for ($index = count($shuffled) - 1; $index > 0; $index--) {
            $swapIndex = random_int(0, $index);
            [$shuffled[$index], $shuffled[$swapIndex]] = [$shuffled[$swapIndex], $shuffled[$index]];
        }

        return $shuffled;
    }

    public function rollDie(): int
    {
        return random_int(1, 6);
    }
}
