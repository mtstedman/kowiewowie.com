#!/usr/bin/env php
<?php

declare(strict_types=1);

use Wowie\Api\Clue\CaseFile;
use Wowie\Api\Clue\ClueGame;
use Wowie\Api\Clue\ClueRuleException;
use Wowie\Api\Clue\Detective;
use Wowie\Api\Clue\Mansion;
use Wowie\Api\Clue\Randomizer;
use Wowie\Api\Clue\Room;
use Wowie\Api\Clue\Suspect;
use Wowie\Api\Clue\Weapon;

require_once __DIR__ . '/../api/bootstrap.php';

final class ScriptedClueRandomizer implements Randomizer
{
    /** @param list<int> $dice */
    public function __construct(private array $dice = [])
    {
    }

    public function shuffle(array $items): array
    {
        return array_values($items);
    }

    public function rollDie(): int
    {
        return array_shift($this->dice) ?? 1;
    }
}

function clueAssertTrue(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function clueAssertFalse(bool $condition, string $message): void
{
    clueAssertTrue(!$condition, $message);
}

function clueAssertSame(mixed $expected, mixed $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new RuntimeException(
            $message . ' (expected ' . var_export($expected, true) . ', got ' . var_export($actual, true) . ')',
        );
    }
}

function clueAssertSameEncoding(array $expected, array $actual, string $message): void
{
    clueAssertSame(
        json_encode($expected, JSON_THROW_ON_ERROR),
        json_encode($actual, JSON_THROW_ON_ERROR),
        $message,
    );
}

/** @param callable(): mixed $callback */
function clueAssertRule(callable $callback, string $code, string $message): void
{
    try {
        $callback();
    } catch (ClueRuleException $error) {
        clueAssertSame($code, $error->ruleCode, $message . ' [wrong rule code]');
        return;
    }
    throw new RuntimeException($message . ' [no ClueRuleException thrown]');
}

/** @return array<int, Suspect> */
function clueSeats(int $count): array
{
    $suspects = [
        41 => Suspect::Green,
        17 => Suspect::Scarlett,
        93 => Suspect::Plum,
        22 => Suspect::Mustard,
        58 => Suspect::Peacock,
        35 => Suspect::White,
    ];
    return array_slice($suspects, 0, $count, true);
}

/** @param array<string, mixed> $state */
function clueRestore(array $state, ?ScriptedClueRandomizer $randomizer = null): ClueGame
{
    return ClueGame::fromState($state, new Mansion(), $randomizer ?? new ScriptedClueRandomizer());
}

/** @return array<string, mixed> */
function clueJsonState(ClueGame $game): array
{
    return json_decode(json_encode($game->toState(), JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
}

/** @return array<int, Suspect> */
function standardClueSeats(): array
{
    return [1 => Suspect::Scarlett, 2 => Suspect::Mustard, 3 => Suspect::White];
}

// --- Value objects and setup -------------------------------------------------
$caseFile = new CaseFile(Suspect::Plum, Weapon::Rope, Room::Library);
clueAssertTrue($caseFile->matches(Suspect::Plum, Weapon::Rope, Room::Library), 'case file matches its exact solution');
clueAssertFalse($caseFile->matches(Suspect::Plum, Weapon::Rope, Room::Hall), 'case file rejects a different room');
clueAssertSame($caseFile->toState(), CaseFile::fromState($caseFile->toState())->toState(), 'case file round-trips');

$detective = new Detective(7, Suspect::Peacock, [Weapon::Rope, Room::Hall]);
clueAssertSame(['rope', 'hall'], $detective->matchingCards(Suspect::Scarlett, Weapon::Rope, Room::Hall), 'detective owns hand matching');
$detective->summon();
clueAssertTrue($detective->isSummoned(), 'detective records summons');
clueAssertSame($detective->toState(), Detective::fromState($detective->toState())->toState(), 'detective round-trips');

foreach ([3, 4, 5, 6] as $playerCount) {
    $selectedSeats = clueSeats($playerCount);
    $game = ClueGame::start($selectedSeats, new Mansion(), new ScriptedClueRandomizer());
    $state = $game->toState();
    $allCards = array_values($state['case_file']);
    $handSizes = [];
    foreach ($state['detectives'] as $player) {
        $allCards = [...$allCards, ...$player['hand']];
        $handSizes[] = count($player['hand']);
    }
    clueAssertSame(21, count($allCards), "{$playerCount}-player setup accounts for all cards");
    clueAssertSame(21, count(array_unique($allCards)), "{$playerCount}-player setup has no duplicate card");
    clueAssertTrue(max($handSizes) - min($handSizes) <= 1, "{$playerCount}-player hands are balanced");
    $expectedOrder = array_values(array_filter(
        [17, 22, 35, 41, 58, 93],
        static fn (int $seat): bool => isset($selectedSeats[$seat]),
    ));
    clueAssertSame($expectedOrder, $state['turn_order'], "{$playerCount}-player turn order follows suspect order");
    clueAssertSame(6, count(array_unique($state['tokens'])), 'all suspect tokens have distinct start squares');
    clueAssertSame(6, count(array_unique($state['weapons'])), 'all weapons begin in different rooms');
}

// --- Roll, move, rejection, and end turn ------------------------------------
$game = ClueGame::start(standardClueSeats(), new Mansion(), new ScriptedClueRandomizer([1, 2, 3, 4]));
clueAssertSame([
    'phase' => 'start',
    'turn_seat' => 1,
    'turn_number' => 1,
    'turn_order' => [1, 2, 3],
    'dice' => null,
    'detectives' => [
        ['seat' => 1, 'suspect' => 'scarlett', 'status' => 'active', 'card_count' => 6],
        ['seat' => 2, 'suspect' => 'mustard', 'status' => 'active', 'card_count' => 6],
        ['seat' => 3, 'suspect' => 'white', 'status' => 'active', 'card_count' => 6],
    ],
    'tokens' => [
        'scarlett' => 'r0c7',
        'mustard' => 'r7c23',
        'white' => 'r17c23',
        'green' => 'r24c17',
        'peacock' => 'r24c6',
        'plum' => 'r7c0',
    ],
    'weapons' => [
        'candlestick' => 'kitchen',
        'dagger' => 'ballroom',
        'lead_pipe' => 'conservatory',
        'revolver' => 'dining_room',
        'rope' => 'billiard_room',
        'wrench' => 'library',
    ],
    'winner_seat' => null,
    'termination' => null,
    'pending' => null,
    'solution' => null,
    'hand' => [],
    'known_cards' => [],
    'options' => [
        'can_roll' => false,
        'destinations' => [],
        'passage' => null,
        'can_suggest' => false,
        'can_accuse' => false,
        'can_end_turn' => false,
        'show_cards' => [],
    ],
    'log' => [],
], $game->viewFor(null), 'null viewer receives the complete redacted initial view');
clueAssertSame(1, $game->turnSeat(), 'Scarlett starts');
clueAssertRule(static fn () => $game->roll(2), 'not_your_turn', 'wrong seat cannot roll');
clueAssertRule(static fn () => $game->moveTo(1, 'r0c8'), 'wrong_phase', 'move is rejected before rolling');
$game->roll(1);
clueAssertSame([1, 2], $game->viewFor(1)['dice'], 'roll uses two injected dice');
clueAssertRule(static fn () => $game->roll(1), 'wrong_phase', 'rolling twice is rejected');
clueAssertRule(static fn () => $game->moveTo(1, 'kitchen'), 'unreachable_destination', 'unreachable room is rejected');
$destinations = $game->viewFor(1)['options']['destinations'];
$hallway = null;
foreach ($destinations as $destination) {
    if (Room::tryFrom($destination) === null) {
        $hallway = $destination;
        break;
    }
}
clueAssertTrue(is_string($hallway), 'roll exposes a reachable hallway destination');
$game->moveTo(1, $hallway);
clueAssertSame('end', $game->viewFor(1)['phase'], 'hallway movement leads to end phase');
$game->endTurn(1);
clueAssertSame(2, $game->turnSeat(), 'ending advances in turn order');
clueAssertSame(2, $game->viewFor(null)['turn_number'], 'turn number advances');

// --- Passage, suggestion, disproof, summons, and view hiding ----------------
$state = ClueGame::start(standardClueSeats(), new Mansion(), new ScriptedClueRandomizer())->toState();
$state['tokens']['scarlett'] = 'study';
$passageGame = clueRestore($state);
$passageGame->takePassage(1);
clueAssertSame('kitchen', $passageGame->viewFor(null)['tokens']['scarlett'], 'secret passage moves the token');
clueAssertSame('suggest', $passageGame->viewFor(null)['phase'], 'passage leads to suggestion');
clueAssertRule(static fn () => $passageGame->takePassage(1), 'wrong_phase', 'passage is only available at start');

$state = ClueGame::start(standardClueSeats(), new Mansion(), new ScriptedClueRandomizer())->toState();
$state['tokens']['scarlett'] = 'study';
$state['phase'] = 'suggest';
$suggestionGame = clueRestore($state, new ScriptedClueRandomizer(array_fill(0, 20, 1)));
$suggestionGame->suggest(1, Suspect::White, Weapon::Revolver);
$pendingView = $suggestionGame->viewFor(1);
clueAssertSame('study', $pendingView['tokens']['white'], 'suggestion moves the suspect token');
clueAssertSame('study', $pendingView['weapons']['revolver'], 'suggestion moves the weapon token');
clueAssertSame('disprove', $pendingView['phase'], 'matching responder must choose a card');
clueAssertSame(2, $pendingView['pending']['responder_seat'], 'first matching seat responds');
clueAssertSame(['white', 'revolver'], $suggestionGame->viewFor(2)['options']['show_cards'], 'responder sees every matching choice');
clueAssertRule(static fn () => $suggestionGame->showCard(3, 'white'), 'not_your_turn', 'wrong responder cannot show');
clueAssertRule(static fn () => $suggestionGame->showCard(2, 'plum'), 'card_not_matching', 'nonmatching card is rejected');
$suggestionGame->showCard(2, 'white');
clueAssertSame('end', $suggestionGame->viewFor(1)['phase'], 'showing a card ends disproof');
clueAssertSame([['card' => 'white', 'from_seat' => 2]], $suggestionGame->viewFor(1)['known_cards'], 'suggester remembers shown card');

$seatOneView = $suggestionGame->viewFor(1);
$seatTwoView = $suggestionGame->viewFor(2);
$seatThreeView = $suggestionGame->viewFor(3);
$nullView = $suggestionGame->viewFor(null);
$lastLog = array_key_last($seatOneView['log']);
clueAssertSame('white', $seatOneView['log'][$lastLog]['card'], 'recipient sees shown card in log');
clueAssertSame('white', $seatTwoView['log'][$lastLog]['card'], 'shower sees shown card in log');
clueAssertSame(null, $seatThreeView['log'][$lastLog]['card'], 'other seat cannot see shown card');
clueAssertSame(null, $nullView['log'][$lastLog]['card'], 'null viewer cannot see shown card');
clueAssertSame([], $nullView['hand'], 'null viewer has no hand');
clueAssertSame(null, $nullView['solution'], 'unsolved solution is hidden');
clueAssertSame([], $nullView['options']['destinations'], 'null viewer has no private movement options');
clueAssertFalse($nullView['options']['can_roll'], 'null viewer has no controls');
clueAssertSame($suggestionGame->toState()['detectives'][2]['hand'], $seatThreeView['hand'], 'viewer sees own hand');
clueAssertFalse(array_key_exists('case_file', $seatOneView), 'client view never contains internal case-file key');

// Compare the complete encoded projection after changing only state hidden from
// seat 3 and from an unseated viewer: two other hands, the case file, and the
// exact card shown between seats 1 and 2.
$hiddenVariant = $suggestionGame->toState();
[$hiddenVariant['detectives'][0]['hand'][0], $hiddenVariant['detectives'][1]['hand'][0]] = [
    $hiddenVariant['detectives'][1]['hand'][0],
    $hiddenVariant['detectives'][0]['hand'][0],
];
$hiddenVariant['case_file'] = ['suspect' => 'plum', 'weapon' => 'rope', 'room' => 'library'];
$hiddenVariant['log'][array_key_last($hiddenVariant['log'])]['card'] = 'revolver';
$hiddenVariantGame = clueRestore($hiddenVariant);
clueAssertSameEncoding(
    $seatThreeView,
    $hiddenVariantGame->viewFor(3),
    'complete seated bystander view is unchanged when only hidden state changes',
);
clueAssertSameEncoding(
    $nullView,
    $hiddenVariantGame->viewFor(null),
    'complete null view is unchanged when hands, solution, and shown card change',
);

// White was summoned. Advance through Mustard and verify the immediate option.
$suggestionGame->endTurn(1);
$suggestionGame->roll(2);
$suggestionGame->endTurn(2);
clueAssertSame(3, $suggestionGame->turnSeat(), 'summoned detective receives their normal turn');
clueAssertTrue($suggestionGame->viewFor(3)['options']['can_suggest'], 'summoned detective may suggest at start');
$suggestionGame->roll(3);
$suggestionGame->endTurn(3);
$suggestionGame->roll(1);
$suggestionGame->endTurn(1);
$suggestionGame->roll(2);
$suggestionGame->endTurn(2);
clueAssertFalse($suggestionGame->viewFor(3)['options']['can_suggest'], 'unused summoned right expires when that turn ends');

// --- Accusations, eliminated responders, and terminal results ----------------
$solved = ClueGame::start(standardClueSeats(), new Mansion(), new ScriptedClueRandomizer());
$solved->accuse(1, Suspect::Scarlett, Weapon::Candlestick, Room::Kitchen);
clueAssertTrue($solved->isFinished(), 'correct accusation finishes game');
clueAssertSame(1, $solved->winnerSeat(), 'correct accuser wins');
clueAssertSame('solved', $solved->termination(), 'correct accusation uses solved termination');
clueAssertSame(['suspect' => 'scarlett', 'weapon' => 'candlestick', 'room' => 'kitchen'], $solved->viewFor(null)['solution'], 'solution appears after finish');
clueAssertRule(static fn () => $solved->endTurn(1), 'game_finished', 'actions are rejected after finish');

$elimination = ClueGame::start(standardClueSeats(), new Mansion(), new ScriptedClueRandomizer());
$elimination->accuse(1, Suspect::Mustard, Weapon::Candlestick, Room::Kitchen);
clueAssertSame('eliminated', $elimination->viewFor(1)['detectives'][0]['status'], 'wrong accuser is eliminated');
clueAssertSame(2, $elimination->turnSeat(), 'eliminated detective is skipped');
$state = $elimination->toState();
$state['tokens']['mustard'] = 'hall';
$state['phase'] = 'suggest';
$elimination = clueRestore($state);
$elimination->suggest(2, Suspect::Mustard, Weapon::LeadPipe);
clueAssertSame(1, $elimination->viewFor(1)['pending']['responder_seat'], 'eliminated detective still disproves');
$elimination->showCard(1, 'mustard');
clueAssertSame('end', $elimination->viewFor(2)['phase'], 'eliminated responder can show a card');
clueAssertSame([], $elimination->viewFor(1)['known_cards'], 'eliminated shower does not add its own card to known cards');

// An eliminated seat must receive the same complete encoded view when a card
// shown strictly between the two remaining seats, their hands, and the hidden
// case file are changed.
$eliminatedPrivacy = ClueGame::start(standardClueSeats(), new Mansion(), new ScriptedClueRandomizer());
$eliminatedPrivacy->accuse(1, Suspect::Mustard, Weapon::Candlestick, Room::Kitchen);
$privacyState = $eliminatedPrivacy->toState();
$privacyState['tokens']['mustard'] = 'hall';
$privacyState['phase'] = 'suggest';
$eliminatedPrivacy = clueRestore($privacyState);
$eliminatedPrivacy->suggest(2, Suspect::Green, Weapon::Dagger);
$eliminatedPrivacy->showCard(3, 'green');
$eliminatedView = $eliminatedPrivacy->viewFor(1);
clueAssertSame(null, $eliminatedView['log'][array_key_last($eliminatedView['log'])]['card'], 'eliminated bystander cannot see card shown between other seats');
clueAssertSame(null, $eliminatedView['solution'], 'eliminated viewer cannot see unsolved case file');

$eliminatedVariant = $eliminatedPrivacy->toState();
[$eliminatedVariant['detectives'][1]['hand'][0], $eliminatedVariant['detectives'][2]['hand'][0]] = [
    $eliminatedVariant['detectives'][2]['hand'][0],
    $eliminatedVariant['detectives'][1]['hand'][0],
];
$eliminatedVariant['case_file'] = ['suspect' => 'plum', 'weapon' => 'rope', 'room' => 'library'];
$eliminatedVariant['log'][array_key_last($eliminatedVariant['log'])]['card'] = 'dagger';
clueAssertSameEncoding(
    $eliminatedView,
    clueRestore($eliminatedVariant)->viewFor(1),
    'complete eliminated bystander view is unchanged when only other players hidden state changes',
);

$lastDetective = ClueGame::start(standardClueSeats(), new Mansion(), new ScriptedClueRandomizer());
$lastDetective->accuse(1, Suspect::Mustard, Weapon::Candlestick, Room::Kitchen);
$lastDetective->accuse(2, Suspect::Mustard, Weapon::Candlestick, Room::Kitchen);
clueAssertTrue($lastDetective->isFinished(), 'one remaining active detective finishes game');
clueAssertSame(3, $lastDetective->winnerSeat(), 'last active detective wins');
clueAssertSame('last_detective', $lastDetective->termination(), 'last detective termination is stable');

// --- Leaving in each flow-sensitive role ------------------------------------
$currentLeaves = ClueGame::start(standardClueSeats(), new Mansion(), new ScriptedClueRandomizer());
$currentLeaves->leave(1);
clueAssertSame(2, $currentLeaves->turnSeat(), 'current leaver advances turn');
clueAssertSame('left', $currentLeaves->viewFor(1)['detectives'][0]['status'], 'leaver status is public');

$state = ClueGame::start(standardClueSeats(), new Mansion(), new ScriptedClueRandomizer())->toState();
$state['tokens']['scarlett'] = 'study';
$state['phase'] = 'suggest';
$responderLeaves = clueRestore($state);
$responderLeaves->suggest(1, Suspect::White, Weapon::Revolver);
$responderLeaves->leave(2);
clueAssertSame('end', $responderLeaves->viewFor(1)['phase'], 'departed responder is resolved automatically');
clueAssertSame([['card' => 'white', 'from_seat' => 2]], $responderLeaves->viewFor(1)['known_cards'], 'automatic disproof is visible only to suggester');
clueAssertSame(null, $responderLeaves->viewFor(3)['log'][array_key_last($responderLeaves->viewFor(3)['log'])]['card'], 'automatic shown card is hidden from third seat');

$state = ClueGame::start(standardClueSeats(), new Mansion(), new ScriptedClueRandomizer())->toState();
$state['tokens']['scarlett'] = 'study';
$state['phase'] = 'suggest';
$suggesterLeaves = clueRestore($state);
$suggesterLeaves->suggest(1, Suspect::White, Weapon::Revolver);
$suggesterLeaves->leave(1);
clueAssertSame(null, $suggesterLeaves->viewFor(null)['pending'], 'leaving suggester drops pending disproof');
clueAssertSame(2, $suggesterLeaves->turnSeat(), 'leaving suggester advances turn');
clueAssertSame('start', $suggesterLeaves->viewFor(2)['phase'], 'game continues after suggester leaves');

// --- JSON-safe state round-trips in every phase ------------------------------
$phaseGames = [];
$phaseGames['start'] = ClueGame::start(standardClueSeats(), new Mansion(), new ScriptedClueRandomizer());
$phaseGames['move'] = ClueGame::start(standardClueSeats(), new Mansion(), new ScriptedClueRandomizer([2, 2]));
$phaseGames['move']->roll(1);
$state = ClueGame::start(standardClueSeats(), new Mansion(), new ScriptedClueRandomizer())->toState();
$state['tokens']['scarlett'] = 'study';
$state['phase'] = 'suggest';
$phaseGames['suggest'] = clueRestore($state);
$phaseGames['disprove'] = clueRestore($state);
$phaseGames['disprove']->suggest(1, Suspect::White, Weapon::Revolver);
$phaseGames['end'] = clueRestore($phaseGames['disprove']->toState());
$phaseGames['end']->showCard(2, 'white');
$phaseGames['finished'] = ClueGame::start(standardClueSeats(), new Mansion(), new ScriptedClueRandomizer());
$phaseGames['finished']->accuse(1, Suspect::Scarlett, Weapon::Candlestick, Room::Kitchen);

foreach ($phaseGames as $phase => $phaseGame) {
    $jsonState = clueJsonState($phaseGame);
    $restored = clueRestore($jsonState, new ScriptedClueRandomizer([6, 6]));
    clueAssertSame($jsonState, $restored->toState(), "{$phase} state survives JSON round-trip");
    clueAssertSame($phaseGame->viewFor(null), $restored->viewFor(null), "{$phase} public view survives round-trip");
}

$continuedOriginal = clueRestore($phaseGames['disprove']->toState());
$continuedRestored = clueRestore(clueJsonState($phaseGames['disprove']));
$continuedOriginal->showCard(2, 'white');
$continuedRestored->showCard(2, 'white');
clueAssertSame($continuedOriginal->toState(), $continuedRestored->toState(), 'play continues identically after disprove round-trip');

fwrite(STDOUT, "clue rules: ok\n");
