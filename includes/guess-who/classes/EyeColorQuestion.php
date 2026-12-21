<?php

declare(strict_types=1);

namespace Wowie\Api\GuessWho;

final class EyeColorQuestion extends Question
{
    private function __construct(private readonly string $eyeColor)
    {
        parent::__construct(
            'eye-color-' . $eyeColor,
            'eye_color',
            'Does your person have ' . $eyeColor . ' eyes?',
        );
    }

    public static function create(string $eyeColor): self
    {
        if (!in_array($eyeColor, ['brown', 'blue', 'green'], true)) {
            throw new \InvalidArgumentException('Unknown eye color question.');
        }

        return new self($eyeColor);
    }

    public function matches(Character $character): bool
    {
        return $character->eyeColor === $this->eyeColor;
    }
}
