<?php

declare(strict_types=1);

namespace Wowie\Api\GuessWho;

final class HairStyleQuestion extends Question
{
    private function __construct(private readonly string $hairStyle, string $label)
    {
        parent::__construct('hair-style-' . $hairStyle, 'hair_style', $label);
    }

    public static function create(string $hairStyle): self
    {
        $label = match ($hairStyle) {
            'short', 'long', 'curly' => 'Does your person have ' . $hairStyle . ' hair?',
            'bald' => 'Is your person bald?',
            default => throw new \InvalidArgumentException('Unknown hair style question.'),
        };

        return new self($hairStyle, $label);
    }

    public function matches(Character $character): bool
    {
        return $character->hairStyle === $this->hairStyle;
    }
}
