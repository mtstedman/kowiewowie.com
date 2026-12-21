<?php

declare(strict_types=1);

namespace Wowie\Api\Hearthmere;

final class TidingDeck
{
    public const COUNTS = [
        'lantern_watch' => 12,
        'festival' => 4,
        'trailblazers' => 3,
        'bounty' => 3,
        'toll' => 2,
    ];

    /** @return list<string> */
    public static function shuffled(Randomizer $random): array
    {
        $cards = [];
        foreach (self::COUNTS as $card => $count) {
            array_push($cards, ...array_fill(0, $count, $card));
        }
        $cards = array_values($random->shuffle($cards));
        if (count($cards) !== 24 || !self::hasCounts($cards, self::COUNTS)) {
            throw new HearthmereRuleException('invalid_randomizer', 'The randomizer returned an invalid tiding shuffle.');
        }
        return $cards;
    }

    /** @param list<string> $cards */
    public static function validCards(array $cards): bool
    {
        foreach ($cards as $card) {
            if (!is_string($card) || !array_key_exists($card, self::COUNTS)) {
                return false;
            }
        }
        return true;
    }

    /** @param list<string> $cards @param array<string,int> $expected */
    private static function hasCounts(array $cards, array $expected): bool
    {
        $actual = array_count_values($cards);
        ksort($actual);
        ksort($expected);
        return $actual === $expected;
    }
}
