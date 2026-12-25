<?php

declare(strict_types=1);

namespace Wowie\Api\Mahjong;

/**
 * Compact single-hand scoring: points are the sum of the named fan below.
 * It intentionally omits limits, doubling, payments, and regional patterns.
 */
final class Scorer
{
    public function __construct(private readonly HandEvaluator $evaluator = new HandEvaluator())
    {
    }

    /** @return array{points:int,fan:list<array{name:string,points:int}>} */
    public function score(
        Hand $hand,
        Seat $seat,
        bool $selfDrawn = false,
        Seat $roundWind = Seat::East,
        ?Tile $winningTile = null,
    ): array {
        $structure = $this->evaluator->winningStructure($hand, $winningTile);
        if ($structure === null) {
            throw new \InvalidArgumentException('Only a winning hand can be scored.');
        }
        $fan = [['name' => 'base win', 'points' => 1]];
        if ($selfDrawn) {
            $fan[] = ['name' => 'self-drawn', 'points' => 1];
        }
        if ($structure['seven_pairs']) {
            $fan[] = ['name' => 'seven pairs', 'points' => 4];
        }

        $groups = $structure['groups'];
        foreach ($hand->melds() as $meld) {
            $groups[] = ['type' => $meld->type->value, 'code' => $meld->tiles[0]->code()];
        }
        if (!$structure['seven_pairs'] && !array_filter($groups, static fn (array $group): bool => $group['type'] === 'chow')) {
            $fan[] = ['name' => 'all pungs', 'points' => 3];
        }

        $tiles = $hand->tiles();
        if ($winningTile !== null) {
            $tiles[] = $winningTile;
        }
        foreach ($hand->melds() as $meld) {
            array_push($tiles, ...$meld->tiles);
        }
        $numbered = [];
        $hasHonors = false;
        foreach ($tiles as $tile) {
            if ($tile->suit->isNumbered()) {
                $numbered[$tile->suit->value] = true;
            } else {
                $hasHonors = true;
            }
        }
        if (count($numbered) === 1) {
            $fan[] = ['name' => $hasHonors ? 'half flush' : 'full flush', 'points' => $hasHonors ? 3 : 6];
        }

        foreach ($groups as $group) {
            if (!in_array($group['type'], ['pung', 'kong'], true)) {
                continue;
            }
            if (str_starts_with($group['code'], 'dragon-')) {
                $fan[] = ['name' => 'dragon pung', 'points' => 1];
            }
            if ($group['code'] === 'wind-' . $seat->value) {
                $fan[] = ['name' => 'seat wind pung', 'points' => 1];
            }
            if ($group['code'] === 'wind-' . $roundWind->value) {
                $fan[] = ['name' => 'round wind pung', 'points' => 1];
            }
        }
        return [
            'points' => array_sum(array_column($fan, 'points')),
            'fan' => $fan,
        ];
    }
}
