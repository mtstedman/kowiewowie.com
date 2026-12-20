<?php

declare(strict_types=1);

namespace Wowie\Api\Checkers;

final class Move
{
    /**
     * @param list<string> $path
     * @param list<string> $captures
     */
    public function __construct(
        public readonly Color $color,
        public readonly array $path,
        public readonly array $captures,
        public readonly bool $crowned,
    ) {
        if (count($path) < 2 || !array_is_list($path) || !array_is_list($captures)) {
            throw new \InvalidArgumentException('A move requires an ordered path and capture list.');
        }
        if ($captures !== [] && count($captures) !== count($path) - 1) {
            throw new \InvalidArgumentException('Each capture must correspond to one jump.');
        }
        foreach (array_merge($path, $captures) as $square) {
            if (!is_string($square) || preg_match('/^[a-h][1-8]$/', $square) !== 1) {
                throw new \InvalidArgumentException('Moves must use squares a1 through h8.');
            }
        }
    }

    public function notation(): string
    {
        return implode($this->captures === [] ? '-' : 'x', $this->path);
    }

    /** @return array{color: string, path: list<string>, captures: list<string>, crowned: bool, notation: string} */
    public function toArray(): array
    {
        return [
            'color' => $this->color->value,
            'path' => $this->path,
            'captures' => $this->captures,
            'crowned' => $this->crowned,
            'notation' => $this->notation(),
        ];
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        return new self(
            Color::from((string) ($data['color'] ?? '')),
            is_array($data['path'] ?? null) ? array_values($data['path']) : [],
            is_array($data['captures'] ?? null) ? array_values($data['captures']) : [],
            (bool) ($data['crowned'] ?? false),
        );
    }
}
