#!/usr/bin/env php
<?php

declare(strict_types=1);

use Wowie\Api\Mahjong\Hand;
use Wowie\Api\Mahjong\HandEvaluator;
use Wowie\Api\Mahjong\MahjongGame;
use Wowie\Api\Mahjong\MahjongRuleException;
use Wowie\Api\Mahjong\RandomSource;
use Wowie\Api\Mahjong\Scorer;
use Wowie\Api\Mahjong\Seat;
use Wowie\Api\Mahjong\Suit;
use Wowie\Api\Mahjong\Tile;

require_once __DIR__ . '/../api/bootstrap.php';

set_exception_handler(static function (Throwable $error): void {
    fwrite(STDERR, $error->getMessage() . "\n");
    exit(1);
});

final class ScriptedMahjongRandom implements RandomSource
{
    /** @param list<int> $values */
    public function __construct(private array $values = [])
    {
    }

    public function int(int $min, int $max): int
    {
        if ($this->values === []) {
            return $min;
        }
        return array_shift($this->values);
    }
}

function mjAssertTrue(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function mjAssertSame(mixed $expected, mixed $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new RuntimeException($message . ' (expected ' . var_export($expected, true) . ', got ' . var_export($actual, true) . ')');
    }
}

/** @param callable(): mixed $callback */
function mjAssertRule(callable $callback, string $code, string $message): void
{
    try {
        $callback();
    } catch (MahjongRuleException $error) {
        mjAssertSame($code, $error->errorCode, $message . ' [wrong code]');
        return;
    }
    throw new RuntimeException($message . ' [no MahjongRuleException]');
}

/** @param list<string> $codes @return list<Tile> */
function mjTiles(array $codes, int &$id): array
{
    return array_map(static function (string $code) use (&$id): Tile {
        [$suit, $rank] = explode('-', $code, 2);
        $suitValue = Suit::from($suit);
        return new Tile($id++, $suitValue, $suitValue->isNumbered() ? (int) $rank : $rank);
    }, $codes);
}

/** @param array<string,list<string>> $handCodes @return array<string,mixed> */
function mjState(array $handCodes, string $phase = 'discard', string $current = 'east', array $wallCodes = []): array
{
    $id = 0;
    $hands = [];
    $discards = [];
    foreach (Seat::cases() as $seat) {
        $hands[$seat->value] = (new Hand(mjTiles($handCodes[$seat->value] ?? [], $id)))->toArray();
        $discards[$seat->value] = [];
    }
    $wall = array_map(static fn (Tile $tile): array => $tile->toArray(), mjTiles($wallCodes, $id));
    return [
        'wall' => $wall,
        'hands' => $hands,
        'discards' => $discards,
        'phase' => $phase,
        'current_seat' => $current,
        'turn_number' => 0,
        'last_discard' => null,
        'claims' => [],
        'winner' => null,
        'termination' => null,
        'score' => null,
    ];
}

/** @param array<string,mixed> $state */
function mjOpenClaim(array &$state, string $code = 'dots-3'): int
{
    $id = 130;
    $tile = mjTiles([$code], $id)[0]->toArray();
    $state['discards']['east'][] = $tile;
    $state['last_discard'] = ['seat' => 'east', 'tile' => $tile];
    $state['phase'] = 'claim';
    $state['current_seat'] = 'east';
    return $tile['id'];
}

// Complete deterministic deal and serialization.
$game = MahjongGame::start(new ScriptedMahjongRandom());
$state = $game->toState();
mjAssertSame(14, count($state['hands']['east']['tiles']), 'East starts with fourteen tiles');
foreach (['south', 'west', 'north'] as $seat) {
    mjAssertSame(13, count($state['hands'][$seat]['tiles']), ucfirst($seat) . ' starts with thirteen tiles');
}
mjAssertSame(83, count($state['wall']), 'the undealt wall contains eighty-three tiles');
$all = $state['wall'];
foreach ($state['hands'] as $hand) {
    array_push($all, ...$hand['tiles']);
}
$ids = array_values(array_unique(array_column($all, 'id')));
sort($ids);
mjAssertSame(range(0, 135), $ids, 'all 136 tile ids are present exactly once');
$codes = array_count_values(array_column($all, 'code'));
mjAssertSame(34, count($codes), 'the set has thirty-four tile codes');
foreach ($codes as $copies) {
    mjAssertSame(4, $copies, 'every tile code has four copies');
}
mjAssertSame($state, MahjongGame::fromState($state)->toState(), 'game state round-trips exactly');
$badState = $state;
$badState['wall'][] = $badState['hands']['east']['tiles'][0];
mjAssertRule(static fn () => MahjongGame::fromState($badState), 'invalid_state', 'duplicate tile ids are rejected');

// Winning-hand recognition and simple named fan scoring.
$id = 0;
$standard = new Hand(mjTiles([
    'dots-1', 'dots-2', 'dots-3',
    'bamboo-1', 'bamboo-2', 'bamboo-3',
    'characters-2', 'characters-3', 'characters-4',
    'dragon-red', 'dragon-red', 'dragon-red',
    'wind-east', 'wind-east',
], $id));
$sevenPairs = new Hand(mjTiles([
    'dots-1', 'dots-1', 'dots-2', 'dots-2', 'dots-3', 'dots-3', 'dots-4', 'dots-4',
    'dots-5', 'dots-5', 'dots-6', 'dots-6', 'dots-7', 'dots-7',
], $id));
$losing = new Hand(mjTiles([
    'dots-1', 'dots-2', 'dots-3', 'dots-4', 'dots-5', 'dots-6', 'dots-7', 'dots-8', 'dots-9',
    'bamboo-1', 'bamboo-2', 'bamboo-4', 'bamboo-6', 'dragon-white',
], $id));
$evaluator = new HandEvaluator();
mjAssertTrue($evaluator->isStandard($standard), 'standard four-meld-and-pair hand wins');
mjAssertTrue($evaluator->isSevenPairs($sevenPairs), 'seven pairs wins');
mjAssertTrue(!$evaluator->isWinning($losing), 'a non-winning fourteen-tile hand is rejected');
$sevenScore = (new Scorer())->score($sevenPairs, Seat::East, true);
mjAssertSame(['base win', 'self-drawn', 'seven pairs', 'full flush'], array_column($sevenScore['fan'], 'name'), 'scorer returns named fan items');
mjAssertSame(12, $sevenScore['points'], 'fan points are summed');
$allPungs = new Hand(mjTiles([
    'dots-1', 'dots-1', 'dots-1', 'dots-4', 'dots-4', 'dots-4',
    'dots-7', 'dots-7', 'dots-7', 'dragon-red', 'dragon-red', 'dragon-red',
    'wind-east', 'wind-east',
], $id));
$allPungsScore = (new Scorer())->score($allPungs, Seat::East);
mjAssertSame(['base win', 'all pungs', 'half flush', 'dragon pung'], array_column($allPungsScore['fan'], 'name'), 'pung, flush, and dragon fan are named');
$windPung = new Hand(mjTiles([
    'dots-1', 'dots-1', 'dots-1', 'dots-4', 'dots-4', 'dots-4',
    'dots-7', 'dots-7', 'dots-7', 'wind-east', 'wind-east', 'wind-east',
    'dragon-red', 'dragon-red',
], $id));
$windScore = (new Scorer())->score($windPung, Seat::East);
mjAssertTrue(in_array('seat wind pung', array_column($windScore['fan'], 'name'), true), 'seat-wind pung scores');
mjAssertTrue(in_array('round wind pung', array_column($windScore['fan'], 'name'), true), 'round-wind pung scores');

// Turn enforcement, hidden information, and self-drawn win.
$eastTile = $state['hands']['east']['tiles'][0]['id'];
mjAssertRule(static fn () => $game->applyAction(Seat::South, ['type' => 'discard', 'tile_id' => $eastTile]), 'not_your_turn', 'wrong seat cannot discard');
mjAssertRule(static fn () => $game->applyAction(Seat::East, ['type' => 'discard', 'tile_id' => 999]), 'illegal_discard', 'tile outside the hand cannot be discarded');
$eastView = $game->viewFor(Seat::East);
$spectator = $game->viewFor(null);
mjAssertSame(14, count($eastView['hand']), 'viewer sees own concealed hand');
mjAssertSame([], $spectator['hand'], 'spectator sees no concealed hand');
mjAssertTrue(!array_key_exists('wall', $eastView) && !array_key_exists('wall', $spectator), 'views never expose wall order');
mjAssertSame([], $spectator['legal_actions'], 'spectator receives no legal actions');

$winState = mjState(['east' => array_map(static fn (Tile $tile): string => $tile->code(), $standard->tiles())]);
$winGame = MahjongGame::fromState($winState);
$winGame->applyAction(Seat::East, ['type' => 'declare_win']);
mjAssertSame('win', $winGame->termination(), 'self-drawn declaration ends with win');
mjAssertSame(Seat::East, $winGame->winner(), 'self-drawn declaration records winner');

$kongState = mjState(['east' => ['dots-1', 'dots-1', 'dots-1', 'dots-1']], wallCodes: ['dragon-white']);
$kongGame = MahjongGame::fromState($kongState);
$kongId = $kongState['hands']['east']['tiles'][0]['id'];
$kongGame->applyAction(Seat::East, ['type' => 'declare_kong', 'tile_id' => $kongId]);
$kongMeld = $kongGame->toState()['hands']['east']['melds'][0];
mjAssertSame('kong', $kongMeld['type'], 'concealed kong is declared on the active turn');
mjAssertSame(true, $kongMeld['concealed'], 'concealed kong retains concealed status');
mjAssertSame([null, null, null, null], $kongGame->viewFor(Seat::South)['seats'][0]['melds'][0]['tiles'], 'other viewers see a concealed kong face-down');

// Claim priority: a discard win beats pung and chow.
$claimState = mjState([
    'south' => ['dots-1', 'dots-2'],
    'west' => ['dots-3', 'dots-3'],
    'north' => [
        'dots-1', 'dots-2', 'dots-4', 'dots-5', 'dots-6',
        'bamboo-1', 'bamboo-2', 'bamboo-3',
        'characters-1', 'characters-2', 'characters-3',
        'dragon-red', 'dragon-red',
    ],
]);
mjOpenClaim($claimState);
$claimState['claims'] = ['south' => null, 'west' => null, 'north' => null];
$claimGame = MahjongGame::fromState($claimState);
mjAssertRule(static fn () => $claimGame->applyAction(Seat::East, ['type' => 'discard', 'tile_id' => 130]), 'wrong_phase', 'discard is rejected during a claim window');
$southIds = array_column($claimState['hands']['south']['tiles'], 'id');
$westIds = array_column($claimState['hands']['west']['tiles'], 'id');
$claimGame->applyAction(Seat::South, ['type' => 'claim', 'claim' => 'chow', 'tile_ids' => $southIds]);
$claimGame->applyAction(Seat::West, ['type' => 'claim', 'claim' => 'pung', 'tile_ids' => $westIds]);
$claimGame->applyAction(Seat::North, ['type' => 'claim', 'claim' => 'win', 'tile_ids' => []]);
mjAssertSame(Seat::North, $claimGame->winner(), 'win claim has priority over pung and chow');

$badChowState = mjState(['west' => ['dots-1', 'dots-2']]);
mjOpenClaim($badChowState);
$badChowState['claims'] = ['west' => null];
$badChow = MahjongGame::fromState($badChowState);
mjAssertRule(static fn () => $badChow->applyAction(Seat::West, [
    'type' => 'claim', 'claim' => 'chow', 'tile_ids' => array_column($badChowState['hands']['west']['tiles'], 'id'),
]), 'illegal_claim', 'only the next seat may chow');

foreach ([
    'chow' => ['seat' => Seat::South, 'tiles' => ['dots-1', 'dots-2'], 'wall' => []],
    'pung' => ['seat' => Seat::West, 'tiles' => ['dots-3', 'dots-3'], 'wall' => []],
    'kong' => ['seat' => Seat::North, 'tiles' => ['dots-3', 'dots-3', 'dots-3'], 'wall' => ['dragon-white']],
] as $claimType => $case) {
    $meldState = mjState([$case['seat']->value => $case['tiles']], wallCodes: $case['wall']);
    mjOpenClaim($meldState);
    $meldState['claims'] = [$case['seat']->value => null];
    $meldGame = MahjongGame::fromState($meldState);
    $meldGame->applyAction($case['seat'], [
        'type' => 'claim',
        'claim' => $claimType,
        'tile_ids' => array_column($meldState['hands'][$case['seat']->value]['tiles'], 'id'),
    ]);
    $meld = $meldGame->toState()['hands'][$case['seat']->value]['melds'][0];
    mjAssertSame($claimType, $meld['type'], ucfirst($claimType) . ' claim creates the matching meld');
    mjAssertSame($case['seat'], $meldGame->currentSeat(), ucfirst($claimType) . ' claimant takes the turn');
}

// No eligible claim auto-passes into the next draw; empty wall terminates the hand.
$emptyWall = mjState(['east' => ['dragon-white']]);
$exhausted = MahjongGame::fromState($emptyWall);
$discardId = $emptyWall['hands']['east']['tiles'][0]['id'];
$exhausted->applyAction(Seat::East, ['type' => 'discard', 'tile_id' => $discardId]);
mjAssertSame('wall_exhausted', $exhausted->termination(), 'empty wall ends the game when the next draw is due');
mjAssertSame(null, $exhausted->winner(), 'wall exhaustion has no winner');

$resigned = MahjongGame::start(new ScriptedMahjongRandom());
$resigned->applyAction(Seat::West, ['type' => 'resign']);
mjAssertSame('resign', $resigned->termination(), 'resignation sets resign termination');
mjAssertSame(Seat::North, $resigned->winner(), 'the next seat is recorded as resignation winner');

fwrite(STDOUT, "Mahjong rules tests passed.\n");
