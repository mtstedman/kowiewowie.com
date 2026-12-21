<?php

declare(strict_types=1);

namespace Wowie\Api\Backgammon;

final class Dice
{
    public function __construct(
        public readonly int $first,
        public readonly int $second,
    ) {
        self::assertDie($first);
        self::assertDie($second);
    }

    public static function roll(DiceRoller $roller): self
    {
        return new self($roller->rollDie(), $roller->rollDie());
    }

    /** @return array{0: int, 1: int} */
    public function values(): array
    {
        return [$this->first, $this->second];
    }

    /** @return list<int> */
    public function uses(): array
    {
        return $this->first === $this->second
            ? [$this->first, $this->first, $this->first, $this->first]
            : [$this->first, $this->second];
    }

    private static function assertDie(int $die): void
    {
        if ($die < 1 || $die > 6) {
            throw new \InvalidArgumentException('A die must be between 1 and 6.');
        }
    }
}
