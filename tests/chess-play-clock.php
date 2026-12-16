#!/usr/bin/env php
<?php

declare(strict_types=1);

use Wowie\Api\Chess\ChessRepository;

require __DIR__ . '/../api/bootstrap.php';

function assertChessClockSame(mixed $expected, mixed $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new RuntimeException("{$message}: expected " . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
}

$asOf = new DateTimeImmutable('2026-02-03T04:05:10.750000+00:00');
$whiteRunning = ChessRepository::presentClock([
    'status' => 'active',
    'current_ply' => 4,
    'white_clock_ms' => 1250,
    'black_clock_ms' => 2400,
    'clock_turn_started_at' => '2026-02-03T04:05:05.250000+00:00',
], 'w', $asOf);
assertChessClockSame(6750, $whiteRunning['white_ms'], 'Running segment should be added to White');
assertChessClockSame(2400, $whiteRunning['black_ms'], 'White running segment should not change Black');
assertChessClockSame('white', $whiteRunning['running_color'], 'White should be reported as the running color');
assertChessClockSame(
    ['white_ms', 'black_ms', 'running_color', 'as_of', 'time_control'],
    array_keys($whiteRunning),
    'Clock payload should have the exact shared-contract key set',
);
assertChessClockSame('2026-02-03T04:05:10.750+00:00', $whiteRunning['as_of'], 'Clock payload should report its as-of instant');
assertChessClockSame(null, $whiteRunning['time_control'], 'Clock payload should not enforce a time control');

$blackRunning = ChessRepository::presentClock([
    'status' => 'waiting',
    'current_ply' => 1,
    'white_clock_ms' => 500,
    'black_clock_ms' => 2400,
    'clock_turn_started_at' => '2026-02-03T04:05:10.000000+00:00',
], 'b', $asOf);
assertChessClockSame(500, $blackRunning['white_ms'], 'Black running segment should not change White');
assertChessClockSame(3150, $blackRunning['black_ms'], 'Running segment should be added to Black');
assertChessClockSame('black', $blackRunning['running_color'], 'Black should be reported as the running color');

$beforeFirstMove = ChessRepository::presentClock([
    'status' => 'waiting',
    'current_ply' => 0,
    'white_clock_ms' => 0,
    'black_clock_ms' => 0,
    'clock_turn_started_at' => null,
], 'w', $asOf);
assertChessClockSame(null, $beforeFirstMove['running_color'], 'Clock should not run before White has moved');

$finished = ChessRepository::presentClock([
    'status' => 'completed',
    'current_ply' => 12,
    'white_clock_ms' => 9000,
    'black_clock_ms' => 8000,
    'clock_turn_started_at' => '2026-02-03T04:05:00.000000+00:00',
], 'w', $asOf);
assertChessClockSame(9000, $finished['white_ms'], 'Finished game should not add another running segment');
assertChessClockSame(8000, $finished['black_ms'], 'Finished game should preserve Black total');
assertChessClockSame(null, $finished['running_color'], 'Clock should not run after the game finishes');

fwrite(STDOUT, "Chess play-clock regressions passed.\n");
