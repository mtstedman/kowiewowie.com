<?php

declare(strict_types=1);

namespace Wowie\Api\Mahjong;

final class Wall
{
    /** @param list<Tile> $tiles */
    public function __construct(private array $tiles)
    {
        foreach ($tiles as $tile) {
            if (!$tile instanceof Tile) {
                throw new \InvalidArgumentException('A wall may contain only tiles.');
            }
        }
    }

    public function draw(): ?Tile
    {
        return array_shift($this->tiles);
    }

    public function remaining(): int
    {
        return count($this->tiles);
    }

    /** @return list<Tile> */
    public function tiles(): array
    {
        return $this->tiles;
    }

    /** @return list<array{id:int,suit:string,rank:int|string,code:string}> */
    public function toArray(): array
    {
        return array_map(static fn (Tile $tile): array => $tile->toArray(), $this->tiles);
    }

    /** @param list<mixed> $data */
    public static function fromArray(array $data): self
    {
        $tiles = array_map(static function (mixed $tile): Tile {
            if (!is_array($tile)) {
                throw new \InvalidArgumentException('Invalid wall tile state.');
            }
            return Tile::fromArray($tile);
        }, array_values($data));
        return new self($tiles);
    }
}
