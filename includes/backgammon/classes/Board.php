<?php

declare(strict_types=1);

namespace Wowie\Api\Backgammon;

final class Board
{
    /**
     * @param array<int, array{color: Color, count: int}> $points
     * @param array{white: int, black: int} $bar
     * @param array{white: int, black: int} $off
     */
    private function __construct(
        private readonly array $points,
        private readonly array $bar,
        private readonly array $off,
    ) {
    }

    public static function initial(): self
    {
        return new self(
            [
                1 => ['color' => Color::Black, 'count' => 2],
                6 => ['color' => Color::White, 'count' => 5],
                8 => ['color' => Color::White, 'count' => 3],
                12 => ['color' => Color::Black, 'count' => 5],
                13 => ['color' => Color::White, 'count' => 5],
                17 => ['color' => Color::Black, 'count' => 3],
                19 => ['color' => Color::Black, 'count' => 5],
                24 => ['color' => Color::White, 'count' => 2],
            ],
            ['white' => 0, 'black' => 0],
            ['white' => 0, 'black' => 0],
        );
    }

    /** @param array{points?: mixed, bar?: mixed, off?: mixed} $data */
    public static function fromArray(array $data): self
    {
        $entries = $data['points'] ?? null;
        $barData = $data['bar'] ?? null;
        $offData = $data['off'] ?? null;
        if (!is_array($entries) || !array_is_list($entries) || !is_array($barData) || !is_array($offData)) {
            throw new \InvalidArgumentException('A board must contain points, bar, and off data.');
        }

        $points = [];
        foreach ($entries as $entry) {
            if (!is_array($entry)) {
                throw new \InvalidArgumentException('Each point must be an object.');
            }
            $point = $entry['point'] ?? null;
            $count = $entry['count'] ?? null;
            if (!is_int($point) || $point < 1 || $point > 24 || isset($points[$point])) {
                throw new \InvalidArgumentException('Board points must be unique integers from 1 through 24.');
            }
            if (!is_int($count) || $count < 1 || $count > 15) {
                throw new \InvalidArgumentException('A point checker count must be between 1 and 15.');
            }
            $points[$point] = [
                'color' => Color::from((string) ($entry['color'] ?? '')),
                'count' => $count,
            ];
        }

        $bar = self::readCounts($barData, 'bar');
        $off = self::readCounts($offData, 'off');
        foreach (Color::cases() as $color) {
            $total = $bar[$color->value] + $off[$color->value];
            foreach ($points as $stack) {
                if ($stack['color'] === $color) {
                    $total += $stack['count'];
                }
            }
            if ($total !== 15) {
                throw new \InvalidArgumentException('Each player must have exactly 15 checkers.');
            }
        }

        ksort($points, SORT_NUMERIC);
        return new self($points, $bar, $off);
    }

    /** @return array{points: list<array{point: int, color: string, count: int}>, bar: array{white: int, black: int}, off: array{white: int, black: int}} */
    public function toArray(): array
    {
        $points = $this->points;
        ksort($points, SORT_NUMERIC);
        $entries = [];
        foreach ($points as $point => $stack) {
            $entries[] = ['point' => $point, 'color' => $stack['color']->value, 'count' => $stack['count']];
        }

        return ['points' => $entries, 'bar' => $this->bar, 'off' => $this->off];
    }

    public function pipCount(Color $color): int
    {
        $pips = $this->bar[$color->value] * 25;
        foreach ($this->points as $point => $stack) {
            if ($stack['color'] === $color) {
                $pips += $stack['count'] * $color->distanceToOff($point);
            }
        }
        return $pips;
    }

    public function colorAt(int $point): ?Color
    {
        return $this->points[$point]['color'] ?? null;
    }

    public function countAt(int $point): int
    {
        return $this->points[$point]['count'] ?? 0;
    }

    public function barCount(Color $color): int
    {
        return $this->bar[$color->value];
    }

    public function offCount(Color $color): int
    {
        return $this->off[$color->value];
    }

    /** @return list<int> */
    public function pointsFor(Color $color): array
    {
        $result = [];
        foreach ($this->points as $point => $stack) {
            if ($stack['color'] === $color) {
                $result[] = $point;
            }
        }
        sort($result, SORT_NUMERIC);
        return $result;
    }

    public function allInHome(Color $color): bool
    {
        if ($this->barCount($color) > 0) {
            return false;
        }
        $home = $color->home();
        foreach ($this->pointsFor($color) as $point) {
            if (!in_array($point, $home, true)) {
                return false;
            }
        }
        return true;
    }

    public function furthestOccupiedPoint(Color $color): ?int
    {
        $points = $this->pointsFor($color);
        if ($points === []) {
            return null;
        }
        return $color === Color::White ? max($points) : min($points);
    }

    public function apply(Color $color, Step $step): self
    {
        $points = $this->points;
        $bar = $this->bar;
        $off = $this->off;

        if ($step->from === 'bar') {
            if ($bar[$color->value] < 1) {
                throw new \InvalidArgumentException('There is no checker of that color on the bar.');
            }
            $bar[$color->value]--;
        } else {
            self::removeChecker($points, $step->from, $color);
        }

        $hit = false;
        if ($step->to === 'off') {
            $off[$color->value]++;
        } else {
            $target = $points[$step->to] ?? null;
            if ($target !== null && $target['color'] !== $color) {
                if ($target['count'] >= 2) {
                    throw new \InvalidArgumentException('A blocked point cannot be entered.');
                }
                $hit = true;
                unset($points[$step->to]);
                $bar[$color->opponent()->value]++;
            }
            if (isset($points[$step->to])) {
                $points[$step->to]['count']++;
            } else {
                $points[$step->to] = ['color' => $color, 'count' => 1];
            }
        }

        if ($hit !== $step->hit) {
            throw new \InvalidArgumentException('The step hit flag does not match the board.');
        }
        ksort($points, SORT_NUMERIC);
        return new self($points, $bar, $off);
    }

    public function undo(Color $color, Step $step): self
    {
        $points = $this->points;
        $bar = $this->bar;
        $off = $this->off;

        if ($step->to === 'off') {
            if ($off[$color->value] < 1) {
                throw new \LogicException('Cannot undo a checker that is not borne off.');
            }
            $off[$color->value]--;
        } else {
            self::removeChecker($points, $step->to, $color);
            if ($step->hit) {
                $opponent = $color->opponent();
                if ($bar[$opponent->value] < 1 || isset($points[$step->to])) {
                    throw new \LogicException('Cannot restore the checker hit by this step.');
                }
                $bar[$opponent->value]--;
                $points[$step->to] = ['color' => $opponent, 'count' => 1];
            }
        }

        if ($step->from === 'bar') {
            $bar[$color->value]++;
        } elseif (isset($points[$step->from])) {
            if ($points[$step->from]['color'] !== $color) {
                throw new \LogicException('Cannot restore a checker onto an opposing point.');
            }
            $points[$step->from]['count']++;
        } else {
            $points[$step->from] = ['color' => $color, 'count' => 1];
        }

        ksort($points, SORT_NUMERIC);
        return new self($points, $bar, $off);
    }

    /** @param array<string, mixed> $data @return array{white: int, black: int} */
    private static function readCounts(array $data, string $name): array
    {
        $white = $data['white'] ?? null;
        $black = $data['black'] ?? null;
        if (!is_int($white) || !is_int($black) || $white < 0 || $black < 0 || $white > 15 || $black > 15) {
            throw new \InvalidArgumentException("Board {$name} counts must be integers from 0 through 15.");
        }
        return ['white' => $white, 'black' => $black];
    }

    /** @param array<int, array{color: Color, count: int}> $points */
    private static function removeChecker(array &$points, int $point, Color $color): void
    {
        $stack = $points[$point] ?? null;
        if ($stack === null || $stack['color'] !== $color) {
            throw new \InvalidArgumentException('The source point does not contain that player\'s checker.');
        }
        if ($stack['count'] === 1) {
            unset($points[$point]);
        } else {
            $points[$point]['count']--;
        }
    }
}
