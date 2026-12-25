<?php

declare(strict_types=1);

namespace Wowie\Api\Mahjong;

final class Tile
{
    public function __construct(
        public readonly int $id,
        public readonly Suit $suit,
        public readonly int|string $rank,
    ) {
        if ($id < 0 || $id > 135) {
            throw new \InvalidArgumentException('A tile id must be between 0 and 135.');
        }
        if ($suit->isNumbered()) {
            if (!is_int($rank) || $rank < 1 || $rank > 9) {
                throw new \InvalidArgumentException('A suited tile rank must be between 1 and 9.');
            }
            return;
        }
        $valid = $suit === Suit::Wind
            ? ['east', 'south', 'west', 'north']
            : ['red', 'green', 'white'];
        if (!is_string($rank) || !in_array($rank, $valid, true)) {
            throw new \InvalidArgumentException('The honor tile rank is invalid.');
        }
    }

    public function code(): string
    {
        return $this->suit->value . '-' . $this->rank;
    }

    /** @return array{id: int, suit: string, rank: int|string, code: string} */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'suit' => $this->suit->value,
            'rank' => $this->rank,
            'code' => $this->code(),
        ];
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        if (!is_int($data['id'] ?? null) || !is_string($data['suit'] ?? null)
            || (!is_int($data['rank'] ?? null) && !is_string($data['rank'] ?? null))) {
            throw new \InvalidArgumentException('Invalid tile state.');
        }
        $tile = new self($data['id'], Suit::from($data['suit']), $data['rank']);
        if (isset($data['code']) && $data['code'] !== $tile->code()) {
            throw new \InvalidArgumentException('The tile code is inconsistent.');
        }
        return $tile;
    }
}
