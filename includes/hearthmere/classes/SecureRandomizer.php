<?php

declare(strict_types=1);

namespace Wowie\Api\Hearthmere;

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

    public function pick(int $count): int
    {
        if ($count < 1) {
            throw new \InvalidArgumentException('The number of choices must be positive.');
        }
        return random_int(0, $count - 1);
    }
}
