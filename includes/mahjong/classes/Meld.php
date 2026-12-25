<?php

declare(strict_types=1);

namespace Wowie\Api\Mahjong;

final class Meld
{
    /** @param list<Tile> $tiles */
    public function __construct(
        public readonly MeldType $type,
        public readonly array $tiles,
        public readonly bool $concealed,
    ) {
        if (($type === MeldType::Kong ? 4 : 3) !== count($tiles)) {
            throw new \InvalidArgumentException('The meld has the wrong number of tiles.');
        }
        foreach ($tiles as $tile) {
            if (!$tile instanceof Tile) {
                throw new \InvalidArgumentException('A meld may contain only tiles.');
            }
        }
        $codes = array_map(static fn (Tile $tile): string => $tile->code(), $tiles);
        if ($type === MeldType::Pung || $type === MeldType::Kong) {
            if (count(array_unique($codes)) !== 1) {
                throw new \InvalidArgumentException('Pungs and kongs require matching tiles.');
            }
            return;
        }
        $first = $tiles[0];
        $ranks = array_map(static fn (Tile $tile): int|string => $tile->rank, $tiles);
        sort($ranks);
        if (!$first->suit->isNumbered()
            || array_filter($tiles, static fn (Tile $tile): bool => $tile->suit !== $first->suit) !== []
            || !is_int($ranks[0]) || $ranks !== [$ranks[0], $ranks[0] + 1, $ranks[0] + 2]) {
            throw new \InvalidArgumentException('A chow requires three consecutive suited tiles.');
        }
    }

    /** @return array{type: string, concealed: bool, tiles: list<array{id:int,suit:string,rank:int|string,code:string}>} */
    public function toArray(): array
    {
        return [
            'type' => $this->type->value,
            'concealed' => $this->concealed,
            'tiles' => array_map(static fn (Tile $tile): array => $tile->toArray(), $this->tiles),
        ];
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        if (!is_string($data['type'] ?? null) || !is_bool($data['concealed'] ?? null) || !is_array($data['tiles'] ?? null)) {
            throw new \InvalidArgumentException('Invalid meld state.');
        }
        $tiles = array_map(static function (mixed $tile): Tile {
            if (!is_array($tile)) {
                throw new \InvalidArgumentException('Invalid meld tile state.');
            }
            return Tile::fromArray($tile);
        }, array_values($data['tiles']));
        return new self(MeldType::from($data['type']), $tiles, $data['concealed']);
    }
}
