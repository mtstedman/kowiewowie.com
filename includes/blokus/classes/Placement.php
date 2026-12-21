<?php

declare(strict_types=1);

namespace Wowie\Api\Blokus;

final class Placement
{
    public function __construct(
        public readonly string $pieceId,
        public readonly int $rotation,
        public readonly bool $reflected,
        public readonly int $x,
        public readonly int $y,
    ) {
        if ($rotation < 0 || $rotation > 3) {
            throw new BlokusRuleException('invalid_transform', 'Rotation must be an integer from 0 through 3.');
        }
    }

    /** @return list<array{int, int}> */
    public function cells(Piece $piece): array
    {
        if ($piece->id !== $this->pieceId) {
            throw new \InvalidArgumentException('The placement and piece identifiers must match.');
        }

        $transformed = [];
        foreach ($piece->cells as [$cellX, $cellY]) {
            if ($this->reflected) {
                $cellX = -$cellX;
            }
            for ($step = 0; $step < $this->rotation; $step++) {
                [$cellX, $cellY] = [-$cellY, $cellX];
            }
            $transformed[] = [$cellX, $cellY];
        }

        $minimumX = min(array_column($transformed, 0));
        $minimumY = min(array_column($transformed, 1));
        $seen = [];
        foreach ($transformed as &$cell) {
            $cell = [$cell[0] - $minimumX + $this->x, $cell[1] - $minimumY + $this->y];
            $key = $cell[0] . ':' . $cell[1];
            if (isset($seen[$key])) {
                throw new \LogicException('A Blokus piece contains duplicate cells.');
            }
            $seen[$key] = true;
        }
        unset($cell);

        usort($transformed, static fn (array $left, array $right): int => [$left[1], $left[0]] <=> [$right[1], $right[0]]);

        return $transformed;
    }
}
