<?php

declare(strict_types=1);

namespace Wowie\Api\Mahjong;

final class Hand
{
    /** @param list<Tile> $tiles @param list<Meld> $melds */
    public function __construct(
        private array $tiles = [],
        private array $melds = [],
    ) {
        foreach ($tiles as $tile) {
            if (!$tile instanceof Tile) {
                throw new \InvalidArgumentException('A hand may contain only tiles.');
            }
        }
        foreach ($melds as $meld) {
            if (!$meld instanceof Meld) {
                throw new \InvalidArgumentException('A hand may contain only melds.');
            }
        }
        $this->sort();
    }

    /** @return list<Tile> */
    public function tiles(): array
    {
        return $this->tiles;
    }

    /** @return list<Meld> */
    public function melds(): array
    {
        return $this->melds;
    }

    public function count(): int
    {
        return count($this->tiles);
    }

    public function add(Tile $tile): void
    {
        $this->tiles[] = $tile;
        $this->sort();
    }

    public function tile(int $id): ?Tile
    {
        foreach ($this->tiles as $tile) {
            if ($tile->id === $id) {
                return $tile;
            }
        }
        return null;
    }

    public function remove(int $id): Tile
    {
        foreach ($this->tiles as $index => $tile) {
            if ($tile->id === $id) {
                array_splice($this->tiles, $index, 1);
                return $tile;
            }
        }
        throw new \InvalidArgumentException('The tile is not in the hand.');
    }

    /** @param list<int> $ids @return list<Tile> */
    public function removeMany(array $ids): array
    {
        if (count(array_unique($ids)) !== count($ids)) {
            throw new \InvalidArgumentException('Tile ids must be unique.');
        }
        $removed = [];
        foreach ($ids as $id) {
            if (!is_int($id) || $this->tile($id) === null) {
                throw new \InvalidArgumentException('A selected tile is not in the hand.');
            }
        }
        foreach ($ids as $id) {
            $removed[] = $this->remove($id);
        }
        return $removed;
    }

    /** @return list<Tile> */
    public function matching(string $code): array
    {
        return array_values(array_filter($this->tiles, static fn (Tile $tile): bool => $tile->code() === $code));
    }

    public function addMeld(Meld $meld): void
    {
        if (count($this->melds) >= 4) {
            throw new \InvalidArgumentException('A hand cannot contain more than four melds.');
        }
        $this->melds[] = $meld;
    }

    public function replaceMeld(int $index, Meld $meld): void
    {
        if (!isset($this->melds[$index])) {
            throw new \InvalidArgumentException('The meld does not exist.');
        }
        $this->melds[$index] = $meld;
    }

    /** @return array{tiles:list<array{id:int,suit:string,rank:int|string,code:string}>,melds:list<array<string,mixed>>} */
    public function toArray(): array
    {
        return [
            'tiles' => array_map(static fn (Tile $tile): array => $tile->toArray(), $this->tiles),
            'melds' => array_map(static fn (Meld $meld): array => $meld->toArray(), $this->melds),
        ];
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        if (!is_array($data['tiles'] ?? null) || !is_array($data['melds'] ?? null)) {
            throw new \InvalidArgumentException('Invalid hand state.');
        }
        $tiles = array_map(static function (mixed $tile): Tile {
            if (!is_array($tile)) {
                throw new \InvalidArgumentException('Invalid hand tile state.');
            }
            return Tile::fromArray($tile);
        }, array_values($data['tiles']));
        $melds = array_map(static function (mixed $meld): Meld {
            if (!is_array($meld)) {
                throw new \InvalidArgumentException('Invalid hand meld state.');
            }
            return Meld::fromArray($meld);
        }, array_values($data['melds']));
        return new self($tiles, $melds);
    }

    private function sort(): void
    {
        usort($this->tiles, static fn (Tile $a, Tile $b): int => [$a->suit->value, (string) $a->rank, $a->id] <=> [$b->suit->value, (string) $b->rank, $b->id]);
    }
}
