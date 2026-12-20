#!/usr/bin/env php
<?php

declare(strict_types=1);

use Wowie\Api\Checkers\Board;
use Wowie\Api\Checkers\CheckersGame;
use Wowie\Api\Checkers\CheckersRuleException;
use Wowie\Api\Checkers\Color;
use Wowie\Api\Checkers\King;
use Wowie\Api\Checkers\Man;
use Wowie\Api\Checkers\Move;

require_once __DIR__ . '/../api/bootstrap.php';

function assertTrue(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function assertFalse(bool $condition, string $message): void
{
    assertTrue(!$condition, $message);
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
    } catch (CheckersRuleException $error) {
        assertSame($expectedCode, $error->ruleCode(), $message . ' [wrong rule code]');
        assertTrue($error instanceof InvalidArgumentException, 'CheckersRuleException must extend InvalidArgumentException');
        return;
    }

    throw new RuntimeException($message . ' [no CheckersRuleException thrown]');
}

/**
 * @param list<array{square: string, color: string, king: bool}> $pieces
 * @return array<string, mixed>
 */
function gameState(
    array $pieces,
    string $sideToMove = 'black',
    int $ply = 0,
    int $noProgressPlies = 0,
    ?array $lastMove = null,
): array {
    return [
        'pieces' => $pieces,
        'side_to_move' => $sideToMove,
        'ply' => $ply,
        'no_progress_plies' => $noProgressPlies,
        'winner' => null,
        'termination' => null,
        'last_move' => $lastMove,
    ];
}

/** @return array{square: string, color: string, king: bool} */
function checker(string $square, string $color, bool $king = false): array
{
    return ['square' => $square, 'color' => $color, 'king' => $king];
}

/** @param list<Move> $moves @return list<string> */
function moveNotations(array $moves): array
{
    return array_map(static fn (Move $move): string => $move->notation(), $moves);
}

// --- Value objects and initial position --------------------------------------
assertSame(Color::Red, Color::Black->opponent(), 'black opponent is red');
assertSame(1, Color::Black->forward(), 'black moves up the ranks');
assertSame(-1, Color::Red->forward(), 'red moves down the ranks');
assertSame(8, Color::Black->crownRank(), 'black crowns on rank 8');
assertSame(1, Color::Red->crownRank(), 'red crowns on rank 1');
assertSame([[-1, 1], [1, 1]], (new Man(Color::Black))->directions(), 'man owns forward movement');
assertSame(4, count((new King(Color::Red))->directions()), 'king owns all four diagonal directions');

$game = CheckersGame::start();
assertSame(Color::Black, $game->sideToMove(), 'black moves first');
assertSame(0, $game->ply(), 'initial ply is zero');
assertSame(null, $game->lastMove(), 'initial game has no last move');
assertSame(['black' => 0, 'red' => 0], $game->capturedCounts(), 'initially no pieces are captured');
assertSame(7, count($game->legalMoves()), 'initial position has exactly seven legal moves');

$initialPieces = $game->board()->toArray();
assertSame(24, count($initialPieces), 'initial board has 24 pieces');
$counts = ['black' => 0, 'red' => 0];
foreach ($initialPieces as $piece) {
    $counts[$piece['color']]++;
    assertFalse($piece['king'], 'all initial pieces are men');
    $file = ord($piece['square'][0]) - 96;
    $rank = (int) $piece['square'][1];
    assertSame(0, ($file + $rank) % 2, $piece['square'] . ' must be dark');
    assertTrue(
        $piece['color'] === 'black' ? $rank <= 3 : $rank >= 6,
        $piece['square'] . ' must be in its color starting rows',
    );
}
assertSame(['black' => 12, 'red' => 12], $counts, 'each side starts with 12 men');

$sampleMove = new Move(Color::Black, ['c3', 'e5'], ['d4'], false);
assertSame('c3xe5', $sampleMove->notation(), 'capture notation uses x');
assertSame(
    ['color' => 'black', 'path' => ['c3', 'e5'], 'captures' => ['d4'], 'crowned' => false, 'notation' => 'c3xe5'],
    $sampleMove->toArray(),
    'move serialization has the contract keys',
);
assertSame($sampleMove->toArray(), Move::fromArray($sampleMove->toArray())->toArray(), 'move serialization round-trips');
assertSame('c3-d4', (new Move(Color::Black, ['c3', 'd4'], [], false))->notation(), 'quiet notation uses a dash');

// --- Men, kings, mandatory capture, and free capture choice -----------------
$menBoard = Board::fromArray([
    checker('c3', 'black'),
    checker('h8', 'red'),
]);
assertSame(['c3-b4', 'c3-d4'], moveNotations($menBoard->legalMoves(Color::Black)), 'men move diagonally forward only');

$backwardCaptureBoard = Board::fromArray([
    checker('c3', 'black'),
    checker('b2', 'red'),
    checker('h8', 'red'),
]);
assertSame(
    ['c3-b4', 'c3-d4'],
    moveNotations($backwardCaptureBoard->legalMoves(Color::Black)),
    'a man cannot capture an enemy behind it',
);

$kingBoard = Board::fromArray([
    checker('d4', 'black', true),
    checker('h8', 'red'),
]);
assertSame(
    ['d4-c3', 'd4-c5', 'd4-e3', 'd4-e5'],
    moveNotations($kingBoard->legalMoves(Color::Black)),
    'kings move one step in all four diagonal directions',
);

$kingCircuit = CheckersGame::fromState(gameState([
    checker('c3', 'black', true),
    checker('b4', 'red'),
    checker('d4', 'red'),
    checker('b6', 'red'),
    checker('d6', 'red'),
]));
assertSame(
    ['c3xa5xc7xe5xc3', 'c3xe5xc7xa5xc3'],
    moveNotations($kingCircuit->legalMoves()),
    'a king can capture in every diagonal direction and return through its vacated origin',
);
$kingCircuitMove = $kingCircuit->play(Color::Black, ['c3', 'a5', 'c7', 'e5', 'c3']);
assertSame(4, count($kingCircuitMove->captures), 'king circuit captures all four opponents');
assertSame(4, count(array_unique($kingCircuitMove->captures)), 'no piece is jumped twice in a multi-jump');
assertTrue($kingCircuit->board()->pieceAt('c3') instanceof King, 'the origin remains available as a later landing square');

$mandatoryGame = CheckersGame::fromState(gameState([
    checker('c3', 'black'),
    checker('g3', 'black'),
    checker('d4', 'red'),
    checker('h8', 'red'),
]));
assertSame(['c3xe5'], moveNotations($mandatoryGame->legalMoves()), 'captures suppress every quiet move');
assertRuleCode(
    static fn () => $mandatoryGame->play(Color::Black, ['g3', 'f4']),
    'capture_required',
    'a quiet move is rejected while a capture exists',
);
$beforeCapture = $mandatoryGame->board();
$playedCapture = $mandatoryGame->play(Color::Black, ['c3', 'e5']);
assertSame('c3xe5', $playedCapture->notation(), 'the available capture can be played');
assertTrue($beforeCapture->pieceAt('c3') instanceof Man, 'Board::apply leaves the original board unchanged');
assertSame(null, $mandatoryGame->board()->pieceAt('d4'), 'captured piece is removed');
assertTrue($mandatoryGame->board()->pieceAt('e5') instanceof Man, 'capturing man reaches its landing square');

$choiceBoard = Board::fromArray([
    checker('c3', 'black'),
    checker('b4', 'red'),
    checker('d4', 'red'),
    checker('h8', 'red'),
]);
assertSame(['c3xa5', 'c3xe5'], moveNotations($choiceBoard->legalMoves(Color::Black)), 'either available capture may be chosen');

$lengthChoiceBoard = Board::fromArray([
    checker('a3', 'black'),
    checker('e3', 'black'),
    checker('b4', 'red'),
    checker('f4', 'red'),
    checker('f6', 'red'),
    checker('h8', 'red'),
]);
assertSame(
    ['a3xc5', 'e3xg5xe7'],
    moveNotations($lengthChoiceBoard->legalMoves(Color::Black)),
    'a shorter capture remains legal when another piece has a longer capture',
);

// --- Complete multi-jumps and crowning --------------------------------------
$multiGame = CheckersGame::fromState(gameState([
    checker('c3', 'black'),
    checker('d4', 'red'),
    checker('f6', 'red'),
    checker('h8', 'red'),
]));
assertSame(['c3xe5xg7'], moveNotations($multiGame->legalMoves()), 'multi-jump is represented as one complete move');
assertRuleCode(
    static fn () => $multiGame->play(Color::Black, ['c3', 'e5']),
    'incomplete_capture',
    'a proper prefix of a multi-jump is rejected',
);
$multiMove = $multiGame->play(Color::Black, ['c3', 'e5', 'g7']);
assertSame(['d4', 'f6'], $multiMove->captures, 'multi-jump records every jumped square');
assertSame(null, $multiGame->board()->pieceAt('c3'), 'multi-jump origin is empty');
assertSame(null, $multiGame->board()->pieceAt('d4'), 'first jumped piece is removed');
assertSame(null, $multiGame->board()->pieceAt('f6'), 'second jumped piece is removed');

$crownGame = CheckersGame::fromState(gameState([
    checker('b6', 'black'),
    checker('c7', 'red'),
    checker('e7', 'red'),
]));
assertSame(['b6xd8'], moveNotations($crownGame->legalMoves()), 'crowning ends a capture even when a new king could continue');
$crownMove = $crownGame->play(Color::Black, ['b6', 'd8']);
assertTrue($crownMove->crowned, 'move records crowning');
assertTrue($crownGame->board()->pieceAt('d8') instanceof King, 'man becomes a king on the crown rank');
assertTrue($crownGame->board()->pieceAt('e7') instanceof Man, 'post-crown backward jump is not taken');

// --- Turn validation and every rule code ------------------------------------
assertRuleCode(
    static fn () => CheckersGame::start()->play(Color::Red, ['f6', 'e5']),
    'not_your_turn',
    'red cannot play on black turn',
);
assertRuleCode(
    static fn () => CheckersGame::start()->play(Color::Black, ['a1', 'b2']),
    'illegal_move',
    'an unavailable move is illegal',
);

// --- Terminal results --------------------------------------------------------
$noPieces = CheckersGame::fromState(gameState([
    checker('a1', 'black'),
], 'red'));
assertTrue($noPieces->isFinished(), 'a side with no pieces loses immediately on its turn');
assertSame(Color::Black, $noPieces->winner(), 'opponent wins when the side to move has no pieces');
assertSame('no_pieces', $noPieces->termination(), 'no-piece result has the correct termination');
assertRuleCode(
    static fn () => $noPieces->play(Color::Red, ['a1', 'b2']),
    'game_finished',
    'no move is accepted after a no-pieces result',
);

$noMoves = CheckersGame::fromState(gameState([
    checker('a1', 'red'),
    checker('h8', 'black'),
], 'red'));
assertTrue($noMoves->isFinished(), 'a blocked side loses immediately on its turn');
assertSame(Color::Black, $noMoves->winner(), 'opponent wins when the side to move has no move');
assertSame('no_moves', $noMoves->termination(), 'no-move result has the correct termination');

$manProgressReset = CheckersGame::fromState(gameState([
    checker('c3', 'black'),
    checker('h8', 'red', true),
], 'black', 12, 79));
$manProgressReset->play(Color::Black, ['c3', 'b4']);
assertSame(0, $manProgressReset->toState()['no_progress_plies'], 'a quiet man move resets the no-progress count');
assertFalse($manProgressReset->isFinished(), 'a man move at ply 80 does not cause a no-progress draw');

$captureProgressReset = CheckersGame::fromState(gameState([
    checker('c3', 'black', true),
    checker('d4', 'red'),
    checker('h8', 'red', true),
], 'black', 12, 79));
$captureProgressReset->play(Color::Black, ['c3', 'e5']);
assertSame(0, $captureProgressReset->toState()['no_progress_plies'], 'a king capture resets the no-progress count');
assertFalse($captureProgressReset->isFinished(), 'a capture at ply 80 does not cause a no-progress draw');

$progressGame = CheckersGame::fromState(gameState([
    checker('c3', 'black', true),
    checker('f6', 'red', true),
], 'black', 12, 79));
$progressGame->play(Color::Black, ['c3', 'b4']);
assertTrue($progressGame->isFinished(), '80 king quiet plies end the game');
assertSame(null, $progressGame->winner(), 'no-progress result is a draw');
assertSame('no_progress', $progressGame->termination(), 'draw has the no_progress termination');
assertRuleCode(
    static fn () => $progressGame->play(Color::Red, ['f6', 'e5']),
    'game_finished',
    'no move is accepted after a draw',
);

$resigned = CheckersGame::start();
$resigned->resign(Color::Black);
assertTrue($resigned->isFinished(), 'resignation finishes the game');
assertSame(Color::Red, $resigned->winner(), 'resignation awards the game to the opponent');
assertSame('resignation', $resigned->termination(), 'resignation termination is recorded');
assertRuleCode(
    static fn () => $resigned->play(Color::Black, ['a3', 'b4']),
    'game_finished',
    'no move is accepted after resignation',
);

// --- Aggregate state round-trip ---------------------------------------------
$roundTripSource = CheckersGame::fromState(gameState([
    checker('c3', 'black', true),
    checker('f6', 'red', true),
], 'black', 7, 4));
$roundTripSource->play(Color::Black, ['c3', 'b4']);
$encoded = json_encode($roundTripSource->toState(), JSON_THROW_ON_ERROR);
$decoded = json_decode($encoded, true, 512, JSON_THROW_ON_ERROR);
$roundTrip = CheckersGame::fromState($decoded);
assertSame($roundTripSource->toState(), $roundTrip->toState(), 'game state round-trips through JSON');
assertSame(moveNotations($roundTripSource->legalMoves()), moveNotations($roundTrip->legalMoves()), 'legal moves survive state round-trip');
assertSame($roundTripSource->ply(), $roundTrip->ply(), 'ply survives state round-trip');
assertSame(5, $roundTrip->toState()['no_progress_plies'], 'no-progress count survives state round-trip');
assertSame($roundTripSource->lastMove()?->toArray(), $roundTrip->lastMove()?->toArray(), 'last move survives state round-trip');

fwrite(STDOUT, "checkers rules: ok\n");
