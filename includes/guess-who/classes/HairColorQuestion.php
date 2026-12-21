<?php

declare(strict_types=1);

namespace Wowie\Api\GuessWho;

final class HairColorQuestion extends Question
{
    private function __construct(private readonly string $hairColor)
    {
        parent::__construct(
            'hair-color-' . $hairColor,
            'hair_color',
            'Does your person have ' . $hairColor . ' hair?',
        );
    }

    public static function create(string $hairColor): self
    {
        if (!in_array($hairColor, ['black', 'brown', 'blond', 'red', 'white'], true)) {
            throw new \InvalidArgumentException('Unknown hair color question.');
        }

        return new self($hairColor);
    }

    public function matches(Character $character): bool
    {
        return $character->hairColor === $this->hairColor;
    }
}
