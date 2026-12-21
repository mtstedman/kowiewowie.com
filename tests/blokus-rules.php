#!/usr/bin/env php
<?php

declare(strict_types=1);

use Wowie\Api\Blokus\BlokusGame;
use Wowie\Api\Blokus\BlokusRuleException;
use Wowie\Api\Blokus\Color;
use Wowie\Api\Blokus\Piece;
use Wowie\Api\Blokus\Placement;

require_once __DIR__ . '/../api/bootstrap.php';

function assertTrue(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function assertSame(mixed $expected, mixed $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new RuntimeException(
            $message . ' (expected ' . var_export($expected, true) . ', got ' . var_export($actual, true) . ')',
        );
    }
}

/** @param callable(): mixed $callback */
function assertRuleCode(callable $callback, string $expectedCode, string $message): void
{
    try {
        $callback();
    } catch (BlokusRuleException $error) {
        assertSame($expectedCode, $error->ruleCode(), $message . ' [wrong rule code]');
        assertTrue($error instanceof InvalidArgumentException, 'BlokusRuleException must extend InvalidArgumentException');
        return;
    }

    throw new RuntimeException($message . ' [no BlokusRuleException thrown]');
}

/** @return list<list<?string>> */
function blankBoard(): array
{
    return array_fill(0, 20, array_fill(0, 20, null));
}

/**
 * @param list<list<?string>> $board
 * @param array<string, list<string>> $remaining
 * @param list<string> $blocked
 * @param array<string, ?string>|null $lastPiece
 * @return array<string, mixed>
 */
function blokusState(
    array $board,
    array $remaining,
    ?string $currentColor = 'blue',
    array $blocked = [],
    ?string $termination = null,
    ?array $lastPiece = null,
): array {
    return [
        'board' => $board,
        'remaining' => $remaining,
        'current_color' => $currentColor,
        'turn' => 0,
        'blocked' => $blocked,
        'last_piece' => $lastPiece ?? ['blue' => null, 'yellow' => null, 'red' => null, 'green' => null],
        'scores' => ['blue' => 0, 'yellow' => 0, 'red' => 0, 'green' => 0],
        'winners' => [],
        'termination' => $termination,
    ];
}

/** @return array<string, list<string>> */
function remainingPieces(array $overrides = []): array
{
    return array_merge(['blue' => [], 'yellow' => [], 'red' => [], 'green' => []], $overrides);
}

/** @param list<array{int, int}> $cells */
function cellSignature(array $cells): string
{
    usort($cells, static fn (array $left, array $right): int => [$left[1], $left[0]] <=> [$right[1], $right[0]]);
    return implode(';', array_map(static fn (array $cell): string => $cell[0] . ':' . $cell[1], $cells));
}

// --- Catalog and geometry -----------------------------------------------------
$catalog = Piece::catalog();
assertSame(21, count($catalog), 'classic Blokus has 21 pieces per color');
assertSame(89, array_sum(array_map(static fn (array $piece): int => count($piece['cells']), $catalog)), 'the catalog has 89 squares');
assertSame(21, count(array_unique(array_column($catalog, 'id'))), 'piece identifiers are unique');

$canonicalShapes = [];
foreach ($catalog as $definition) {
    $piece = Piece::fromId($definition['id']);
    $orientations = [];
    foreach ([false, true] as $reflected) {
        for ($rotation = 0; $rotation < 4; $rotation++) {
            $cells = (new Placement($piece->id, $rotation, $reflected, 0, 0))->cells($piece);
            assertSame(count($cells), count(array_unique(array_map(static fn (array $cell): string => implode(':', $cell), $cells))), $piece->id . ' has no duplicate cells');
            $orientations[] = cellSignature($cells);
        }
    }
    sort($orientations);
    $canonicalShapes[$piece->id] = $orientations[0];
}
assertSame(21, count(array_unique($canonicalShapes)), 'no two catalog entries are the same free polyomino');

assertSame(
    [[4, 5], [4, 6], [5, 6], [6, 6]],
    (new Placement('L4', 1, true, 4, 5))->cells(Piece::fromId('L4')),
    'placement reflects x, rotates clockwise, normalizes, then translates',
);
assertRuleCode(static fn () => new Placement('I1', 4, false, 0, 0), 'invalid_transform', 'rotation outside 0 through 3 is rejected');
assertSame([0, 0], Color::Blue->corner(), 'blue owns the upper-left corner');
assertSame([19, 0], Color::Yellow->corner(), 'yellow owns the upper-right corner');
assertSame([19, 19], Color::Red->corner(), 'red owns the lower-right corner');
assertSame([0, 19], Color::Green->corner(), 'green owns the lower-left corner');
assertSame([Color::Blue, Color::Yellow, Color::Red, Color::Green], Color::cases(), 'enum order is turn order');

// --- Opening turns and inventory ---------------------------------------------
$opening = BlokusGame::start();
assertSame('blue', $opening->toState()['current_color'], 'blue opens');
assertSame(-89, $opening->toState()['scores']['blue'], 'live score starts at negative remaining squares');
assertRuleCode(
    static fn () => $opening->place(Color::Yellow, new Placement('I1', 0, false, 19, 0)),
    'not_your_turn',
    'out-of-turn placement is rejected',
);
$beforeRejectedOpening = $opening->toState();
assertRuleCode(
    static fn () => $opening->place(Color::Blue, new Placement('I1', 0, false, 1, 0)),
    'starting_corner_required',
    'opening piece must cover the assigned corner',
);
assertSame($beforeRejectedOpening, $opening->toState(), 'a rejected opening leaves state unchanged');
$opening->place(Color::Blue, new Placement('I1', 0, false, 0, 0));
assertSame('yellow', $opening->toState()['current_color'], 'turn advances in color order');
assertTrue(!in_array('I1', $opening->toState()['remaining']['blue'], true), 'placed piece is consumed');
assertSame('I1', $opening->toState()['last_piece']['blue'], 'last piece is persisted for scoring');
assertSame(1, $opening->turn(), 'accepted placement increments the turn');

// --- Contact, overlap, bounds, and immutable rejection -----------------------
$contactBoard = blankBoard();
$contactBoard[0][0] = 'blue';
$contactBoard[2][1] = 'red';
$contactState = blokusState(
    $contactBoard,
    remainingPieces(['blue' => ['I2']]),
    'blue',
    ['yellow', 'red', 'green'],
);

$edgeGame = BlokusGame::fromState($contactState);
$beforeEdge = $edgeGame->toState();
assertRuleCode(
    static fn () => $edgeGame->place(Color::Blue, new Placement('I2', 0, false, 1, 0)),
    'own_edge_contact',
    'a later piece cannot touch its own color by an edge',
);
assertSame($beforeEdge, $edgeGame->toState(), 'edge-contact rejection leaves state unchanged');

$detachedGame = BlokusGame::fromState($contactState);
assertRuleCode(
    static fn () => $detachedGame->place(Color::Blue, new Placement('I2', 0, false, 4, 4)),
    'own_corner_required',
    'a later piece must touch its own color by a corner',
);
$overlapGame = BlokusGame::fromState($contactState);
assertRuleCode(
    static fn () => $overlapGame->place(Color::Blue, new Placement('I2', 0, false, 0, 0)),
    'overlap',
    'occupied cells cannot be covered',
);
$boundsGame = BlokusGame::fromState($contactState);
assertRuleCode(
    static fn () => $boundsGame->place(Color::Blue, new Placement('I2', 0, false, -1, 1)),
    'out_of_bounds',
    'all transformed cells must remain in bounds',
);
$unknownGame = BlokusGame::fromState($contactState);
assertRuleCode(
    static fn () => $unknownGame->place(Color::Blue, new Placement('NOPE', 0, false, 1, 1)),
    'unknown_piece',
    'unknown piece identifiers are rejected',
);
$reusedGame = BlokusGame::fromState($contactState);
assertRuleCode(
    static fn () => $reusedGame->place(Color::Blue, new Placement('I1', 0, false, 1, 1)),
    'piece_already_used',
    'known pieces absent from inventory cannot be reused',
);

$opponentContact = BlokusGame::fromState($contactState);
$opponentContact->place(Color::Blue, new Placement('I2', 0, false, 1, 1));
assertSame('blue', $opponentContact->toState()['board'][1][1], 'opponent edge contact is allowed');
assertSame('red', $opponentContact->toState()['board'][2][1], 'opponent piece remains beside the placement');

// --- Skipped colors, finish, scores, and winners -----------------------------
$skipGame = BlokusGame::fromState(blokusState(
    blankBoard(),
    remainingPieces(['blue' => ['I1'], 'red' => ['I1']]),
));
$skipGame->place(Color::Blue, new Placement('I1', 0, false, 0, 0));
assertSame('red', $skipGame->toState()['current_color'], 'yellow is skipped when it cannot place');
assertTrue(in_array('yellow', $skipGame->toState()['blocked'], true), 'skipped color is recorded as blocked');
$skipGame->place(Color::Red, new Placement('I1', 0, false, 19, 19));
assertTrue($skipGame->isFinished(), 'game finishes when no color can place');
assertSame('no_legal_moves', $skipGame->termination(), 'no-legal-moves termination is recorded');
assertSame(null, $skipGame->currentColor(), 'finished game has no current color');
assertSame(['blue', 'red'], $skipGame->toState()['winners'], 'tied top scores produce all winners in turn order');
$finishedState = $skipGame->toState();
assertRuleCode(
    static fn () => $skipGame->place(Color::Blue, new Placement('I2', 0, false, 1, 1)),
    'game_finished',
    'finished game rejects further placements',
);
assertSame($finishedState, $skipGame->toState(), 'finished-game rejection leaves state unchanged');

$scored = BlokusGame::fromState(blokusState(
    blankBoard(),
    remainingPieces(['red' => ['I1']]),
    null,
    ['blue', 'yellow', 'red', 'green'],
    'no_legal_moves',
    ['blue' => 'I1', 'yellow' => 'I2', 'red' => null, 'green' => 'I1'],
));
assertSame(['blue' => 20, 'yellow' => 15, 'red' => -1, 'green' => 20], $scored->scores(), 'scores include remaining squares and finish bonuses');
assertSame([Color::Blue, Color::Green], $scored->winners(), 'all tied winners are exposed as colors');

// --- Aggregate state round-trip ----------------------------------------------
$encoded = json_encode($opening->toState(), JSON_THROW_ON_ERROR);
$decoded = json_decode($encoded, true, 512, JSON_THROW_ON_ERROR);
$roundTrip = BlokusGame::fromState($decoded);
assertSame($opening->toState(), $roundTrip->toState(), 'active game state round-trips through JSON');
assertSame($scored->toState(), BlokusGame::fromState($scored->toState())->toState(), 'finished game state round-trips exactly');

fwrite(STDOUT, "blokus rules: ok\n");
