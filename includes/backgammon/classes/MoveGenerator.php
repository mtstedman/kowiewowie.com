<?php

declare(strict_types=1);

namespace Wowie\Api\Backgammon;

final class MoveGenerator
{
    /** @param list<int> $remaining @return list<Step> */
    public function legalSteps(Board $board, Color $color, array $remaining): array
    {
        $remaining = array_values($remaining);
        if ($remaining === []) {
            return [];
        }

        $candidates = $this->rawSteps($board, $color, $remaining);
        if ($candidates === []) {
            return [];
        }

        $memo = [];
        $scored = [];
        $maximum = 0;
        foreach ($candidates as $step) {
            $nextBoard = $board->apply($color, $step);
            $nextDice = self::removeDie($remaining, $step->die);
            $score = 1 + $this->maxUses($nextBoard, $color, $nextDice, $memo);
            $scored[] = [$step, $score];
            $maximum = max($maximum, $score);
        }

        $legal = [];
        foreach ($scored as [$step, $score]) {
            if ($score === $maximum) {
                $legal[] = $step;
            }
        }

        if ($maximum === 1 && count(array_unique($remaining, SORT_NUMERIC)) > 1) {
            $highest = max(array_map(static fn (Step $step): int => $step->die, $legal));
            $legal = array_values(array_filter($legal, static fn (Step $step): bool => $step->die === $highest));
        }

        usort($legal, static function (Step $left, Step $right): int {
            $leftKey = sprintf('%02d:%s:%s', 7 - $left->die, (string) $left->from, (string) $left->to);
            $rightKey = sprintf('%02d:%s:%s', 7 - $right->die, (string) $right->from, (string) $right->to);
            return strcmp($leftKey, $rightKey);
        });
        return $legal;
    }

    /** @param list<int> $remaining @param array<string, int> $memo */
    private function maxUses(Board $board, Color $color, array $remaining, array &$memo): int
    {
        if ($remaining === []) {
            return 0;
        }
        $sorted = $remaining;
        sort($sorted, SORT_NUMERIC);
        $key = json_encode($board->toArray(), JSON_THROW_ON_ERROR) . ':' . implode(',', $sorted);
        if (isset($memo[$key])) {
            return $memo[$key];
        }

        $maximum = 0;
        foreach ($this->rawSteps($board, $color, $remaining) as $step) {
            $uses = 1 + $this->maxUses(
                $board->apply($color, $step),
                $color,
                self::removeDie($remaining, $step->die),
                $memo,
            );
            $maximum = max($maximum, $uses);
        }
        return $memo[$key] = $maximum;
    }

    /** @param list<int> $remaining @return list<Step> */
    private function rawSteps(Board $board, Color $color, array $remaining): array
    {
        $steps = [];
        $dice = array_values(array_unique($remaining, SORT_NUMERIC));
        foreach ($dice as $die) {
            if (!is_int($die) || $die < 1 || $die > 6) {
                throw new \InvalidArgumentException('Remaining dice must be integers from 1 through 6.');
            }

            if ($board->barCount($color) > 0) {
                $to = $color->entryPoint($die);
                if ($this->canLand($board, $color, $to)) {
                    $steps[] = new Step('bar', $to, $die, $board->colorAt($to) === $color->opponent());
                }
                continue;
            }

            foreach ($board->pointsFor($color) as $from) {
                $to = $from + ($color->direction() * $die);
                if ($to >= 1 && $to <= 24) {
                    if ($this->canLand($board, $color, $to)) {
                        $steps[] = new Step($from, $to, $die, $board->colorAt($to) === $color->opponent());
                    }
                    continue;
                }

                if (!$board->allInHome($color)) {
                    continue;
                }
                $distance = $color->distanceToOff($from);
                if ($die === $distance || ($die > $distance && $board->furthestOccupiedPoint($color) === $from)) {
                    $steps[] = new Step($from, 'off', $die, false);
                }
            }
        }

        return $steps;
    }

    private function canLand(Board $board, Color $color, int $point): bool
    {
        return $board->colorAt($point) !== $color->opponent() || $board->countAt($point) === 1;
    }

    /** @param list<int> $dice @return list<int> */
    private static function removeDie(array $dice, int $die): array
    {
        $index = array_search($die, $dice, true);
        if ($index === false) {
            throw new \LogicException('The selected die is not available.');
        }
        unset($dice[$index]);
        return array_values($dice);
    }
}
