<?php

declare(strict_types=1);

namespace Wowie\Api\Mahjong;

final class HandEvaluator
{
    public function isWinning(Hand $hand, ?Tile $additional = null): bool
    {
        return $this->winningStructure($hand, $additional) !== null;
    }

    public function isSevenPairs(Hand $hand, ?Tile $additional = null): bool
    {
        if ($hand->melds() !== []) {
            return false;
        }
        $counts = $this->counts($hand, $additional);
        return array_sum($counts) === 14
            && count($counts) === 7
            && array_reduce($counts, static fn (bool $valid, int $count): bool => $valid && $count === 2, true);
    }

    public function isStandard(Hand $hand, ?Tile $additional = null): bool
    {
        $structure = $this->standardStructure($hand, $additional);
        return $structure !== null;
    }

    /** @return null|array{seven_pairs:bool,groups:list<array{type:string,code:string}>} */
    public function winningStructure(Hand $hand, ?Tile $additional = null): ?array
    {
        if ($this->isSevenPairs($hand, $additional)) {
            return ['seven_pairs' => true, 'groups' => []];
        }
        $groups = $this->standardStructure($hand, $additional);
        return $groups === null ? null : ['seven_pairs' => false, 'groups' => $groups];
    }

    /** @return null|list<array{type:string,code:string}> */
    private function standardStructure(Hand $hand, ?Tile $additional): ?array
    {
        $needed = 4 - count($hand->melds());
        if ($needed < 0) {
            return null;
        }
        $counts = $this->counts($hand, $additional);
        if (array_sum($counts) !== ($needed * 3) + 2) {
            return null;
        }
        foreach ($counts as $pair => $count) {
            if ($count < 2) {
                continue;
            }
            $remaining = $counts;
            $remaining[$pair] -= 2;
            if ($remaining[$pair] === 0) {
                unset($remaining[$pair]);
            }
            $groups = $this->meldGroups($remaining, $needed);
            if ($groups !== null) {
                array_unshift($groups, ['type' => 'pair', 'code' => $pair]);
                return $groups;
            }
        }
        return null;
    }

    /** @param array<string,int> $counts @return null|list<array{type:string,code:string}> */
    private function meldGroups(array $counts, int $needed): ?array
    {
        $counts = array_filter($counts, static fn (int $count): bool => $count > 0);
        if ($counts === []) {
            return $needed === 0 ? [] : null;
        }
        if ($needed === 0) {
            return null;
        }
        ksort($counts);
        $code = array_key_first($counts);
        if ($counts[$code] >= 3) {
            $next = $counts;
            $next[$code] -= 3;
            $rest = $this->meldGroups($next, $needed - 1);
            if ($rest !== null) {
                array_unshift($rest, ['type' => 'pung', 'code' => $code]);
                return $rest;
            }
        }
        [$suit, $rank] = $this->codeParts($code);
        if ($suit !== null && $rank <= 7) {
            $second = $suit . '-' . ($rank + 1);
            $third = $suit . '-' . ($rank + 2);
            if (($counts[$second] ?? 0) > 0 && ($counts[$third] ?? 0) > 0) {
                $next = $counts;
                foreach ([$code, $second, $third] as $part) {
                    $next[$part]--;
                }
                $rest = $this->meldGroups($next, $needed - 1);
                if ($rest !== null) {
                    array_unshift($rest, ['type' => 'chow', 'code' => $code]);
                    return $rest;
                }
            }
        }
        return null;
    }

    /** @return array{0:?string,1:int} */
    private function codeParts(string $code): array
    {
        foreach ([Suit::Dots, Suit::Bamboo, Suit::Characters] as $suit) {
            $prefix = $suit->value . '-';
            if (str_starts_with($code, $prefix)) {
                return [$suit->value, (int) substr($code, strlen($prefix))];
            }
        }
        return [null, 0];
    }

    /** @return array<string,int> */
    private function counts(Hand $hand, ?Tile $additional): array
    {
        $counts = [];
        foreach ($hand->tiles() as $tile) {
            $counts[$tile->code()] = ($counts[$tile->code()] ?? 0) + 1;
        }
        if ($additional !== null) {
            $counts[$additional->code()] = ($counts[$additional->code()] ?? 0) + 1;
        }
        ksort($counts);
        return $counts;
    }
}
