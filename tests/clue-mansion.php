#!/usr/bin/env php
<?php

declare(strict_types=1);

use Wowie\Api\Clue\Card;
use Wowie\Api\Clue\ClueRuleException;
use Wowie\Api\Clue\Mansion;
use Wowie\Api\Clue\Room;
use Wowie\Api\Clue\SecureRandomizer;
use Wowie\Api\Clue\Suspect;
use Wowie\Api\Clue\Weapon;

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

/** @param list<string> $values */
function assertContains(string $needle, array $values, string $message): void
{
    assertTrue(in_array($needle, $values, true), $message);
}

/** @param list<string> $values */
function assertNotContains(string $needle, array $values, string $message): void
{
    assertTrue(!in_array($needle, $values, true), $message);
}

/** @return array{0: int, 1: int} */
function coordinates(string $square): array
{
    if (preg_match('/^r(\d+)c(\d+)$/', $square, $matches) !== 1) {
        throw new RuntimeException('Invalid square in board definition: ' . $square);
    }
    return [(int) $matches[1], (int) $matches[2]];
}

$cards = [...Suspect::cases(), ...Weapon::cases(), ...Room::cases()];
assertSame(6, count(Suspect::cases()), 'Clue has six suspects');
assertSame(6, count(Weapon::cases()), 'Clue has six weapons');
assertSame(9, count(Room::cases()), 'Clue has nine rooms');
assertSame(21, count(array_unique(array_map(static fn (Card $card): string => $card->id(), $cards))), 'card ids are unique');
foreach ($cards as $card) {
    assertTrue($card instanceof Card, 'every Clue card implements Card');
}

assertSame(Room::Kitchen, Room::Study->secretPassage(), 'study passage leads to kitchen');
assertSame(Room::Study, Room::Kitchen->secretPassage(), 'kitchen passage leads to study');
assertSame(Room::Conservatory, Room::Lounge->secretPassage(), 'lounge passage leads to conservatory');
assertSame(Room::Lounge, Room::Conservatory->secretPassage(), 'conservatory passage leads to lounge');
foreach ([Room::Ballroom, Room::DiningRoom, Room::BilliardRoom, Room::Library, Room::Hall] as $room) {
    assertSame(null, $room->secretPassage(), $room->value . ' has no passage');
}

$definition = Mansion::definition();
assertSame(25, $definition['rows'], 'mansion has 25 rows');
assertSame(24, $definition['columns'], 'mansion has 24 columns');
assertSame(25, count($definition['grid']), 'mansion grid has 25 rows');
foreach ($definition['grid'] as $row) {
    assertSame(24, strlen($row), 'each mansion row has 24 columns');
    assertTrue(preg_match('/^[.#KBCDILOHS]+$/', $row) === 1, 'mansion grid uses only documented codes');
}

$roomCodes = array_column($definition['rooms'], 'code', 'id');
foreach ($definition['rooms'] as $room) {
    $code = $room['code'];
    $cells = [];
    foreach ($definition['grid'] as $row => $line) {
        for ($column = 0; $column < 24; $column++) {
            if ($line[$column] === $code) {
                $cells["{$row}:{$column}"] = true;
            }
        }
    }
    assertTrue($cells !== [], $room['id'] . ' has cells');
    $pending = [array_key_first($cells)];
    $seen = [];
    while ($pending !== []) {
        $cell = array_pop($pending);
        if (isset($seen[$cell])) {
            continue;
        }
        $seen[$cell] = true;
        [$row, $column] = array_map('intval', explode(':', $cell));
        foreach ([[-1, 0], [0, 1], [1, 0], [0, -1]] as [$dr, $dc]) {
            $next = ($row + $dr) . ':' . ($column + $dc);
            if (isset($cells[$next]) && !isset($seen[$next])) {
                $pending[] = $next;
            }
        }
    }
    assertSame(count($cells), count($seen), $room['id'] . ' is one connected block');
}

$starts = array_values($definition['starts']);
assertSame(6, count(array_unique($starts)), 'start squares are distinct');
foreach ($starts as $square) {
    [$row, $column] = coordinates($square);
    assertSame('.', $definition['grid'][$row][$column], $square . ' is hallway');
    assertTrue($row === 0 || $row === 24 || $column === 0 || $column === 23, $square . ' is on the perimeter');
}
foreach (Suspect::cases() as $suspect) {
    assertSame($definition['starts'][$suspect->value], Mansion::startSquare($suspect), $suspect->value . ' start matches definition');
}

$expectedDoorCounts = [
    'study' => 1,
    'hall' => 3,
    'lounge' => 1,
    'library' => 2,
    'billiard_room' => 2,
    'dining_room' => 2,
    'conservatory' => 1,
    'ballroom' => 4,
    'kitchen' => 1,
];
$doorCounts = array_fill_keys(array_keys($expectedDoorCounts), 0);
$sideDelta = ['top' => [-1, 0], 'right' => [0, 1], 'bottom' => [1, 0], 'left' => [0, -1]];
foreach ($definition['doors'] as $door) {
    $doorCounts[$door['room']]++;
    [$row, $column] = coordinates($door['square']);
    assertSame('.', $definition['grid'][$row][$column], $door['square'] . ' is hallway');
    [$dr, $dc] = $sideDelta[$door['side']];
    assertSame($roomCodes[$door['room']], $definition['grid'][$row + $dr][$column + $dc], $door['square'] . ' touches its room');
    assertSame(Room::from($door['room']), Mansion::doorRoom($door['square']), $door['square'] . ' resolves its room');
}
assertSame($expectedDoorCounts, $doorCounts, 'door counts match classic board');
assertSame(null, Mansion::doorRoom('r7c7'), 'ordinary hallway is not a door');

foreach ($starts as $start) {
    $reachable = Mansion::destinations($start, 100, []);
    foreach (Room::cases() as $room) {
        assertContains($room->value, $reachable, $room->value . ' is reachable from ' . $start);
    }
}

$oneStep = Mansion::destinations('r7c7', 1, []);
assertContains('r6c7', $oneStep, 'one step reaches an adjacent hallway square');
assertNotContains('r5c7', $oneStep, 'step limit prevents a second hallway step');
assertNotContains('r7c7', Mansion::destinations('r7c7', 20, []), 'starting square is excluded');

assertContains('study', Mansion::destinations('r5c4', 1, []), 'a door enters its room in one step');
assertContains('r5c4', Mansion::destinations('study', 1, []), 'a room exits to its door in one step');
assertNotContains('r6c4', Mansion::destinations('study', 1, []), 'leaving a room consumes the step at the door');
assertNotContains('r6c14', Mansion::destinations('r6c10', 2, []), 'movement cannot pass through a room');

$blocked = Mansion::destinations('r7c7', 2, ['r6c7']);
assertNotContains('r6c7', $blocked, 'a blocked square cannot be entered');
assertNotContains('r5c7', $blocked, 'a blocked square cannot be crossed');
assertSame([], Mansion::destinations('study', 10, ['r5c4']), 'a room with every exit blocked has no destinations');

$ruleError = new ClueRuleException('illegal_move', 'That move is not legal.');
assertSame('illegal_move', $ruleError->ruleCode, 'Clue rule exceptions expose their stable rule code');
assertTrue($ruleError instanceof InvalidArgumentException, 'Clue rule exceptions extend InvalidArgumentException');

$randomizer = new SecureRandomizer();
$items = range(1, 12);
$shuffled = $randomizer->shuffle($items);
sort($shuffled);
assertSame($items, $shuffled, 'secure shuffle preserves every item');
$die = $randomizer->rollDie();
assertTrue($die >= 1 && $die <= 6, 'die roll is between one and six');

echo "Clue mansion tests passed.\n";
