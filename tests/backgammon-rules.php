#!/usr/bin/env php
<?php

declare(strict_types=1);

use Wowie\Api\Backgammon\BackgammonGame;
use Wowie\Api\Backgammon\BackgammonRuleException;
use Wowie\Api\Backgammon\Board;
use Wowie\Api\Backgammon\Color;
use Wowie\Api\Backgammon\DiceRoller;
use Wowie\Api\Backgammon\Step;

require_once __DIR__ . '/../api/bootstrap.php';

final class ScriptedBackgammonDice implements DiceRoller
{
    /** @param list<int> $dice */
    public function __construct(private array $dice)
    {
    }

    public function rollDie(): int
    {
        if ($this->dice === []) {
            throw new RuntimeException('Scripted dice exhausted.');
        }
        return array_shift($this->dice);
    }
}

function bgAssertTrue(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function bgAssertSame(mixed $expected, mixed $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new RuntimeException($message . ' (expected ' . var_export($expected, true) . ', got ' . var_export($actual, true) . ')');
    }
}

/** @param callable(): mixed $callback */
function bgAssertRule(callable $callback, string $code, string $message): void
{
    try {
        $callback();
    } catch (BackgammonRuleException $error) {
        bgAssertSame($code, $error->ruleCode(), $message . ' [wrong code]');
        return;
    }
    throw new RuntimeException($message . ' [no BackgammonRuleException]');
}

/**
 * @param list<array{point: int, color: string, count: int}> $points
 * @param array{white?: int, black?: int} $bar
 * @param array{white?: int, black?: int} $off
 * @return array{points: list<array{point: int, color: string, count: int}>, bar: array{white: int, black: int}, off: array{white: int, black: int}}
 */
function bgBoard(array $points, array $bar = [], array $off = []): array
{
    $bar = ['white' => $bar['white'] ?? 0, 'black' => $bar['black'] ?? 0];
    $totals = ['white' => $bar['white'], 'black' => $bar['black']];
    foreach ($points as $point) {
        $totals[$point['color']] += $point['count'];
    }
    return [
        'points' => $points,
        'bar' => $bar,
        'off' => [
            'white' => $off['white'] ?? 15 - $totals['white'],
            'black' => $off['black'] ?? 15 - $totals['black'],
        ],
    ];
}

/** @param array<string, mixed> $board @param null|array<string, mixed> $turn @return array<string, mixed> */
function bgState(array $board, string $side = 'white', string $phase = 'move', ?array $turn = null): array
{
    if ($phase === 'move' && $turn === null) {
        $turn = ['dice' => [1, 2], 'remaining' => [1, 2], 'steps' => []];
    }
    return [
        'board' => $board,
        'side_to_move' => $side,
        'phase' => $phase,
        'opening_roll' => ['white' => 6, 'black' => 1],
        'turn' => $turn,
        'turn_number' => 0,
        'last_turn' => null,
        'winner' => null,
        'termination' => null,
        'win_type' => null,
    ];
}

/** @param list<Step> $steps @return list<array{from: int|string, to: int|string, die: int, hit: bool}> */
function bgSteps(array $steps): array
{
    return array_map(static fn (Step $step): array => $step->toArray(), $steps);
}

function bgAssertTotals(Board $board, string $message): void
{
    $totals = ['white' => $board->barCount(Color::White) + $board->offCount(Color::White), 'black' => $board->barCount(Color::Black) + $board->offCount(Color::Black)];
    foreach ($board->toArray()['points'] as $point) {
        $totals[$point['color']] += $point['count'];
    }
    bgAssertSame(['white' => 15, 'black' => 15], $totals, $message);
}

// Initial position and opening roll.
bgAssertSame(Color::Black, Color::White->opponent(), 'white opponent is black');
bgAssertSame(-1, Color::White->direction(), 'white moves from high to low points');
bgAssertSame([19, 20, 21, 22, 23, 24], Color::Black->home(), 'black home is points 19 through 24');
$initial = Board::initial();
bgAssertSame([
    ['point' => 1, 'color' => 'black', 'count' => 2],
    ['point' => 6, 'color' => 'white', 'count' => 5],
    ['point' => 8, 'color' => 'white', 'count' => 3],
    ['point' => 12, 'color' => 'black', 'count' => 5],
    ['point' => 13, 'color' => 'white', 'count' => 5],
    ['point' => 17, 'color' => 'black', 'count' => 3],
    ['point' => 19, 'color' => 'black', 'count' => 5],
    ['point' => 24, 'color' => 'white', 'count' => 2],
], $initial->toArray()['points'], 'initial points match the standard position');
bgAssertSame(167, $initial->pipCount(Color::White), 'white initial pip count');
bgAssertSame(167, $initial->pipCount(Color::Black), 'black initial pip count');
bgAssertTotals($initial, 'initial board preserves all checkers');

$opening = BackgammonGame::start(new ScriptedBackgammonDice([3, 3, 2, 5]));
bgAssertSame(Color::Black, $opening->sideToMove(), 'opening ties reroll and higher black die starts');
bgAssertSame(['white' => 2, 'black' => 5], $opening->toState()['opening_roll'], 'only decisive opening roll is stored');
bgAssertSame([2, 5], $opening->toState()['turn']['dice'], 'opening player uses both opening dice');
bgAssertSame('move', $opening->phase(), 'opening starts directly in move phase');
$whiteOpening = BackgammonGame::start(new ScriptedBackgammonDice([6, 1]));
bgAssertSame(Color::White, $whiteOpening->sideToMove(), 'higher white opening die starts');

$doubleGame = BackgammonGame::fromState(bgState($initial->toArray(), 'white', 'roll'));
$doubleGame->roll(Color::White, new ScriptedBackgammonDice([4, 4]));
bgAssertSame([4, 4, 4, 4], $doubleGame->toState()['turn']['remaining'], 'doubles provide four uses');

// Blocking, hits, and bar priority.
$blocked = BackgammonGame::fromState(bgState(bgBoard([
    ['point' => 8, 'color' => 'white', 'count' => 1],
    ['point' => 6, 'color' => 'black', 'count' => 2],
    ['point' => 7, 'color' => 'black', 'count' => 1],
])));
$blockedSteps = bgSteps($blocked->legalSteps());
bgAssertTrue(!in_array(['from' => 8, 'to' => 6, 'die' => 2, 'hit' => false], $blockedSteps, true), 'two opposing checkers block a point');
bgAssertTrue(in_array(['from' => 8, 'to' => 7, 'die' => 1, 'hit' => true], $blockedSteps, true), 'a blot can be hit');

$whiteBar = BackgammonGame::fromState(bgState(bgBoard([
    ['point' => 10, 'color' => 'white', 'count' => 1],
], ['white' => 1]), 'white', 'move', [
    'dice' => [3, 3], 'remaining' => [3, 3, 3, 3], 'steps' => [],
]));
bgAssertSame(
    [['from' => 'bar', 'to' => 22, 'die' => 3, 'hit' => false]],
    bgSteps($whiteBar->legalSteps()),
    'white must enter from bar before moving a point checker',
);
bgAssertRule(static fn () => $whiteBar->move(Color::White, 10, 7, 3), 'illegal_step', 'white point move is rejected while on bar');
$blackBar = BackgammonGame::fromState(bgState(bgBoard([
    ['point' => 10, 'color' => 'black', 'count' => 1],
], ['black' => 1]), 'black', 'move', [
    'dice' => [4, 4], 'remaining' => [4, 4, 4, 4], 'steps' => [],
]));
bgAssertSame(
    [['from' => 'bar', 'to' => 4, 'die' => 4, 'hit' => false]],
    bgSteps($blackBar->legalSteps()),
    'black must enter from bar before moving a point checker',
);
bgAssertRule(static fn () => $blackBar->move(Color::Black, 10, 14, 4), 'illegal_step', 'black point move is rejected while on bar');

// Bearing off and dice-use priorities.
$exact = BackgammonGame::fromState(bgState(bgBoard([['point' => 4, 'color' => 'white', 'count' => 1]]), 'white', 'move', [
    'dice' => [4, 4], 'remaining' => [4, 4, 4, 4], 'steps' => [],
]));
bgAssertTrue(in_array(['from' => 4, 'to' => 'off', 'die' => 4, 'hit' => false], bgSteps($exact->legalSteps()), true), 'an exact die bears off');
$higher = BackgammonGame::fromState(bgState(bgBoard([
    ['point' => 5, 'color' => 'white', 'count' => 1],
    ['point' => 3, 'color' => 'white', 'count' => 1],
]), 'white', 'move', ['dice' => [6, 6], 'remaining' => [6, 6, 6, 6], 'steps' => []]));
$higherSteps = bgSteps($higher->legalSteps());
bgAssertTrue(in_array(['from' => 5, 'to' => 'off', 'die' => 6, 'hit' => false], $higherSteps, true), 'higher die bears off furthest checker');
bgAssertTrue(!in_array(['from' => 3, 'to' => 'off', 'die' => 6, 'hit' => false], $higherSteps, true), 'higher die cannot skip a checker further back');
$outside = BackgammonGame::fromState(bgState(bgBoard([
    ['point' => 7, 'color' => 'white', 'count' => 1],
    ['point' => 1, 'color' => 'white', 'count' => 1],
]), 'white', 'move', ['dice' => [1, 1], 'remaining' => [1, 1, 1, 1], 'steps' => []]));
bgAssertTrue(!in_array(['from' => 1, 'to' => 'off', 'die' => 1, 'hit' => false], bgSteps($outside->legalSteps()), true), 'cannot bear off while a checker is outside home');

$maximum = BackgammonGame::fromState(bgState(bgBoard([['point' => 2, 'color' => 'white', 'count' => 1]])));
bgAssertSame([['from' => 2, 'to' => 1, 'die' => 1, 'hit' => false]], bgSteps($maximum->legalSteps()), 'step that preserves both dice is required');
bgAssertRule(static fn () => $maximum->move(Color::White, 2, 'off', 2), 'illegal_step', 'step wasting a playable die is rejected');
$higherOnly = BackgammonGame::fromState(bgState(bgBoard([['point' => 1, 'color' => 'white', 'count' => 1]])));
bgAssertSame([['from' => 1, 'to' => 'off', 'die' => 2, 'hit' => false]], bgSteps($higherOnly->legalSteps()), 'higher die is required when only one die can be used');
bgAssertRule(static fn () => $higherOnly->move(Color::White, 1, 'off', 1), 'illegal_step', 'lower die is rejected when higher die can be played');

// Undo, end-turn gating, automatic pass, and round trip.
$hitGame = BackgammonGame::fromState(bgState(bgBoard([
    ['point' => 8, 'color' => 'white', 'count' => 1],
    ['point' => 7, 'color' => 'black', 'count' => 1],
])));
bgAssertRule(static fn () => $hitGame->endTurn(Color::White), 'turn_not_complete', 'cannot end while a legal step remains');
$hitGame->move(Color::White, 8, 7, 1);
bgAssertSame(1, $hitGame->board()->barCount(Color::Black), 'hit checker goes to bar');
bgAssertSame([1, 2], $hitGame->toState()['turn']['dice'], 'moving does not alter rolled dice');
$roundTrip = BackgammonGame::fromState($hitGame->toState());
bgAssertSame($hitGame->toState(), $roundTrip->toState(), 'mid-turn state round-trips exactly');
$roundTrip->undo(Color::White);
bgAssertSame(0, $roundTrip->board()->barCount(Color::Black), 'undo restores hit checker');
bgAssertSame(Color::Black, $roundTrip->board()->colorAt(7), 'restored checker returns to its point');
bgAssertSame([1, 2], $roundTrip->toState()['turn']['remaining'], 'undo restores die availability');
bgAssertSame([1, 2], $roundTrip->toState()['turn']['dice'], 'undo keeps rolled dice');
bgAssertTotals($roundTrip->board(), 'undo preserves all checkers');

$pass = BackgammonGame::fromState(bgState(bgBoard([
    ['point' => 23, 'color' => 'black', 'count' => 2],
    ['point' => 24, 'color' => 'black', 'count' => 2],
], ['white' => 1]), 'white', 'roll'));
$pass->roll(Color::White, new ScriptedBackgammonDice([1, 2]));
bgAssertSame('roll', $pass->phase(), 'unplayable roll immediately advances to next roll phase');
bgAssertSame(Color::Black, $pass->sideToMove(), 'automatic pass changes side');
bgAssertSame(true, $pass->lastTurn()['passed'], 'automatic pass is recorded');
bgAssertSame([], $pass->lastTurn()['steps'], 'automatic pass records no steps');

// Win classification, resignation, and finished-game rejection.
foreach ([
    'single' => bgBoard([
        ['point' => 1, 'color' => 'white', 'count' => 1],
        ['point' => 10, 'color' => 'black', 'count' => 14],
    ], [], ['white' => 14, 'black' => 1]),
    'gammon' => bgBoard([
        ['point' => 1, 'color' => 'white', 'count' => 1],
        ['point' => 10, 'color' => 'black', 'count' => 15],
    ], [], ['white' => 14, 'black' => 0]),
    'backgammon' => bgBoard([
        ['point' => 1, 'color' => 'white', 'count' => 1],
        ['point' => 10, 'color' => 'black', 'count' => 14],
    ], ['black' => 1], ['white' => 14, 'black' => 0]),
] as $expected => $winningBoard) {
    $game = BackgammonGame::fromState(bgState($winningBoard, 'white', 'move', [
        'dice' => [1, 1], 'remaining' => [1, 1, 1, 1], 'steps' => [],
    ]));
    $game->move(Color::White, 1, 'off', 1);
    bgAssertTrue($game->isFinished(), "{$expected} game finishes on fifteenth checker");
    bgAssertSame(Color::White, $game->winner(), "{$expected} winner");
    bgAssertSame('borne_off', $game->termination(), "{$expected} termination");
    bgAssertSame($expected, $game->winType(), "{$expected} classification");
    bgAssertSame(1, $game->turnNumber(), 'winning turn is recorded');
    bgAssertRule(static fn () => $game->resign(Color::Black), 'game_finished', 'no action is accepted after finish');
}

$resigned = BackgammonGame::start(new ScriptedBackgammonDice([6, 1]));
$resigned->resign(Color::White);
bgAssertSame(Color::Black, $resigned->winner(), 'resignation awards win to opponent');
bgAssertSame('single', $resigned->winType(), 'resignation is a single win');
bgAssertSame(0, $resigned->turnNumber(), 'resignation records no turn');
bgAssertSame(null, $resigned->lastTurn(), 'resignation leaves no last turn');
bgAssertRule(static fn () => $resigned->roll(Color::White, new ScriptedBackgammonDice([1, 2])), 'game_finished', 'roll rejected after resignation');
bgAssertRule(static fn () => $resigned->move(Color::White, 6, 5, 1), 'game_finished', 'move rejected after resignation');
bgAssertRule(static fn () => $resigned->undo(Color::White), 'game_finished', 'undo rejected after resignation');
bgAssertRule(static fn () => $resigned->endTurn(Color::White), 'game_finished', 'end turn rejected after resignation');
bgAssertRule(static fn () => $resigned->resign(Color::Black), 'game_finished', 'second resignation rejected after resignation');

fwrite(STDOUT, "Backgammon rules tests passed.\n");
