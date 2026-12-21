<?php

declare(strict_types=1);

namespace Wowie\Api\GuessWho;

final class FacialHairQuestion extends Question
{
    private function __construct(private readonly string $facialHair, string $label)
    {
        parent::__construct($facialHair, 'facial_hair', $label);
    }

    public static function create(string $facialHair): self
    {
        $label = match ($facialHair) {
            'beard' => 'Does your person have a beard?',
            'moustache' => 'Does your person have a moustache?',
            default => throw new \InvalidArgumentException('Unknown facial hair question.'),
        };

        return new self($facialHair, $label);
    }

    public function matches(Character $character): bool
    {
        return match ($this->facialHair) {
            'beard' => $character->beard,
            'moustache' => $character->moustache,
        };
    }
}
