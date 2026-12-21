<?php

declare(strict_types=1);

namespace Wowie\Api\Blokus;

final class Board
{
    public const SIZE = 20;

    /** @param list<list<?string>> $cells */
    private function __construct(private array $cells)
    {
    }

    public static function empty(): self
    {
        return new self(array_fill(0, self::SIZE, array_fill(0, self::SIZE, null)));
    }

    /** @param array<mixed> $state */
    public static function fromArray(array $state): self
    {
        if (!array_is_list($state) || count($state) !== self::SIZE) {
            throw new BlokusRuleException('invalid_state', 'A Blokus board must contain exactly 20 rows.');
        }

        $cells = [];
        foreach ($state as $row) {
            if (!is_array($row) || !array_is_list($row) || count($row) !== self::SIZE) {
                throw new BlokusRuleException('invalid_state', 'Every Blokus board row must contain exactly 20 cells.');
            }
            $normalizedRow = [];
            foreach ($row as $value) {
                if ($value === null) {
                    $normalizedRow[] = null;
                    continue;
                }
                if (!is_string($value)) {
                    throw new BlokusRuleException('invalid_state', 'Blokus board cells must be null or a color string.');
                }
                try {
                    $normalizedRow[] = Color::from($value)->value;
                } catch (\ValueError) {
                    throw new BlokusRuleException('invalid_state', 'A Blokus board cell contains an unknown color.');
                }
            }
            $cells[] = $normalizedRow;
        }

        return new self($cells);
    }

    /** @return list<list<?string>> */
    public function toArray(): array
    {
        return $this->cells;
    }

    public function colorAt(int $x, int $y): ?Color
    {
        if (!$this->isInside($x, $y)) {
            return null;
        }
        $value = $this->cells[$y][$x];

        return $value === null ? null : Color::from($value);
    }

    public function hasColor(Color $color): bool
    {
        foreach ($this->cells as $row) {
            if (in_array($color->value, $row, true)) {
                return true;
            }
        }

        return false;
    }

    public function canPlace(Color $color, Piece $piece, Placement $placement): bool
    {
        try {
            $this->assertPlacement($color, $piece, $placement);
            return true;
        } catch (BlokusRuleException) {
            return false;
        }
    }

    public function withPlacement(Color $color, Piece $piece, Placement $placement): self
    {
        $this->assertPlacement($color, $piece, $placement);
        $cells = $this->cells;
        foreach ($placement->cells($piece) as [$x, $y]) {
            $cells[$y][$x] = $color->value;
        }

        return new self($cells);
    }

    /** @return list<array{int, int}> */
    public function anchors(Color $color): array
    {
        if (!$this->hasColor($color)) {
            return [$color->corner()];
        }

        $anchors = [];
        foreach ($this->cells as $y => $row) {
            foreach ($row as $x => $value) {
                if ($value !== $color->value) {
                    continue;
                }
                foreach ([[-1, -1], [1, -1], [-1, 1], [1, 1]] as [$dx, $dy]) {
                    $anchorX = $x + $dx;
                    $anchorY = $y + $dy;
                    if (!$this->isInside($anchorX, $anchorY) || $this->cells[$anchorY][$anchorX] !== null) {
                        continue;
                    }
                    $anchors[$anchorX . ':' . $anchorY] = [$anchorX, $anchorY];
                }
            }
        }

        return array_values($anchors);
    }

    private function assertPlacement(Color $color, Piece $piece, Placement $placement): void
    {
        $placedCells = $placement->cells($piece);
        foreach ($placedCells as [$x, $y]) {
            if (!$this->isInside($x, $y)) {
                throw new BlokusRuleException('out_of_bounds', 'The piece must remain inside the Blokus board.');
            }
        }
        foreach ($placedCells as [$x, $y]) {
            if ($this->cells[$y][$x] !== null) {
                throw new BlokusRuleException('overlap', 'Blokus pieces cannot overlap occupied cells.');
            }
        }

        if (!$this->hasColor($color)) {
            if (!in_array($color->corner(), $placedCells, true)) {
                throw new BlokusRuleException('starting_corner_required', 'The first piece must cover the color\'s assigned corner.');
            }
            return;
        }

        $touchesCorner = false;
        foreach ($placedCells as [$x, $y]) {
            foreach ([[-1, 0], [1, 0], [0, -1], [0, 1]] as [$dx, $dy]) {
                if ($this->isOwnCell($color, $x + $dx, $y + $dy)) {
                    throw new BlokusRuleException('own_edge_contact', 'A piece cannot share an edge with another piece of its color.');
                }
            }
            foreach ([[-1, -1], [1, -1], [-1, 1], [1, 1]] as [$dx, $dy]) {
                if ($this->isOwnCell($color, $x + $dx, $y + $dy)) {
                    $touchesCorner = true;
                }
            }
        }

        if (!$touchesCorner) {
            throw new BlokusRuleException('own_corner_required', 'A piece must touch another piece of its color at a corner.');
        }
    }

    private function isOwnCell(Color $color, int $x, int $y): bool
    {
        return $this->isInside($x, $y) && $this->cells[$y][$x] === $color->value;
    }

    private function isInside(int $x, int $y): bool
    {
        return $x >= 0 && $x < self::SIZE && $y >= 0 && $y < self::SIZE;
    }
}
