<?php

declare(strict_types=1);

namespace Wowie\Api\GuessWho;

final class AccessoryQuestion extends Question
{
    private function __construct(private readonly string $accessory, string $label)
    {
        parent::__construct($accessory, 'accessory', $label);
    }

    public static function create(string $accessory): self
    {
        $label = match ($accessory) {
            'glasses' => 'Does your person wear glasses?',
            'hat' => 'Does your person wear a hat?',
            'earrings' => 'Does your person wear earrings?',
            default => throw new \InvalidArgumentException('Unknown accessory question.'),
        };

        return new self($accessory, $label);
    }

    public function matches(Character $character): bool
    {
        return match ($this->accessory) {
            'glasses' => $character->glasses,
            'hat' => $character->hat,
            'earrings' => $character->earrings,
        };
    }
}
