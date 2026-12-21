<?php

declare(strict_types=1);

namespace Wowie\Api\Blokus;

final class Piece
{
    /** @param list<array{int, int}> $cells */
    private function __construct(
        public readonly string $id,
        public readonly array $cells,
    ) {
    }

    /** @return list<array{id: string, cells: list<array{int, int}>}> */
    public static function catalog(): array
    {
        return [
            ['id' => 'I1', 'cells' => [[0, 0]]],
            ['id' => 'I2', 'cells' => [[0, 0], [1, 0]]],
            ['id' => 'I3', 'cells' => [[0, 0], [1, 0], [2, 0]]],
            ['id' => 'V3', 'cells' => [[0, 0], [0, 1], [1, 1]]],
            ['id' => 'I4', 'cells' => [[0, 0], [1, 0], [2, 0], [3, 0]]],
            ['id' => 'O4', 'cells' => [[0, 0], [1, 0], [0, 1], [1, 1]]],
            ['id' => 'T4', 'cells' => [[0, 0], [1, 0], [2, 0], [1, 1]]],
            ['id' => 'L4', 'cells' => [[0, 0], [0, 1], [0, 2], [1, 2]]],
            ['id' => 'Z4', 'cells' => [[0, 0], [1, 0], [1, 1], [2, 1]]],
            ['id' => 'F5', 'cells' => [[1, 0], [2, 0], [0, 1], [1, 1], [1, 2]]],
            ['id' => 'I5', 'cells' => [[0, 0], [1, 0], [2, 0], [3, 0], [4, 0]]],
            ['id' => 'L5', 'cells' => [[0, 0], [0, 1], [0, 2], [0, 3], [1, 3]]],
            ['id' => 'N5', 'cells' => [[0, 0], [0, 1], [1, 1], [1, 2], [1, 3]]],
            ['id' => 'P5', 'cells' => [[0, 0], [1, 0], [0, 1], [1, 1], [0, 2]]],
            ['id' => 'T5', 'cells' => [[0, 0], [1, 0], [2, 0], [1, 1], [1, 2]]],
            ['id' => 'U5', 'cells' => [[0, 0], [2, 0], [0, 1], [1, 1], [2, 1]]],
            ['id' => 'V5', 'cells' => [[0, 0], [0, 1], [0, 2], [1, 2], [2, 2]]],
            ['id' => 'W5', 'cells' => [[0, 0], [0, 1], [1, 1], [1, 2], [2, 2]]],
            ['id' => 'X5', 'cells' => [[1, 0], [0, 1], [1, 1], [2, 1], [1, 2]]],
            ['id' => 'Y5', 'cells' => [[0, 0], [0, 1], [0, 2], [0, 3], [1, 1]]],
            ['id' => 'Z5', 'cells' => [[0, 0], [1, 0], [1, 1], [1, 2], [2, 2]]],
        ];
    }

    public static function fromId(string $id): self
    {
        foreach (self::catalog() as $definition) {
            if ($definition['id'] === $id) {
                return new self($definition['id'], $definition['cells']);
            }
        }

        throw new BlokusRuleException('unknown_piece', 'The requested Blokus piece does not exist.');
    }

    public function size(): int
    {
        return count($this->cells);
    }
}
