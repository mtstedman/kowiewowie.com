<?php

declare(strict_types=1);

namespace Wowie\Api\GuessWho;

final class Character
{
    private function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly ?string $hairColor,
        public readonly string $hairStyle,
        public readonly string $eyeColor,
        public readonly bool $glasses,
        public readonly bool $hat,
        public readonly bool $beard,
        public readonly bool $moustache,
        public readonly bool $earrings,
        public readonly string $skinTone,
    ) {
        if (preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $id) !== 1 || $name === '') {
            throw new \InvalidArgumentException('Characters require a lowercase slug id and name.');
        }
        if (!in_array($hairStyle, ['short', 'long', 'curly', 'bald'], true)) {
            throw new \InvalidArgumentException('Unknown hair style.');
        }
        if ($hairStyle === 'bald' ? $hairColor !== null : !in_array($hairColor, ['black', 'brown', 'blond', 'red', 'white'], true)) {
            throw new \InvalidArgumentException('Hair color must be null only for bald characters.');
        }
        if (!in_array($eyeColor, ['brown', 'blue', 'green'], true)) {
            throw new \InvalidArgumentException('Unknown eye color.');
        }
        if (!in_array($skinTone, ['light', 'medium', 'tan', 'dark'], true)) {
            throw new \InvalidArgumentException('Unknown skin tone.');
        }
    }

    public static function create(
        string $id,
        string $name,
        ?string $hairColor,
        string $hairStyle,
        string $eyeColor,
        bool $glasses,
        bool $hat,
        bool $beard,
        bool $moustache,
        bool $earrings,
        string $skinTone,
    ): self {
        return new self(
            $id,
            $name,
            $hairColor,
            $hairStyle,
            $eyeColor,
            $glasses,
            $hat,
            $beard,
            $moustache,
            $earrings,
            $skinTone,
        );
    }

    /** @return array{id: string, name: string, hair_color: ?string, hair_style: string, eye_color: string, glasses: bool, hat: bool, beard: bool, moustache: bool, earrings: bool, skin_tone: string} */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'hair_color' => $this->hairColor,
            'hair_style' => $this->hairStyle,
            'eye_color' => $this->eyeColor,
            'glasses' => $this->glasses,
            'hat' => $this->hat,
            'beard' => $this->beard,
            'moustache' => $this->moustache,
            'earrings' => $this->earrings,
            'skin_tone' => $this->skinTone,
        ];
    }
}
