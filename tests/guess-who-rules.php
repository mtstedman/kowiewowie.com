#!/usr/bin/env php
<?php

declare(strict_types=1);

use Wowie\Api\GuessWho\AccessoryQuestion;
use Wowie\Api\GuessWho\CharacterRoster;
use Wowie\Api\GuessWho\EyeColorQuestion;
use Wowie\Api\GuessWho\FacialHairQuestion;
use Wowie\Api\GuessWho\GuessWhoGame;
use Wowie\Api\GuessWho\GuessWhoRuleException;
use Wowie\Api\GuessWho\HairColorQuestion;
use Wowie\Api\GuessWho\HairStyleQuestion;
use Wowie\Api\GuessWho\QuestionCatalogue;
use Wowie\Api\GuessWho\SeatColor;
use Wowie\Api\GuessWho\Turn;

require_once __DIR__ . '/../api/bootstrap.php';

function gwAssertTrue(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function gwAssertFalse(bool $condition, string $message): void
{
    gwAssertTrue(!$condition, $message);
}

function gwAssertSame(mixed $expected, mixed $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new RuntimeException(
            $message . ' (expected ' . var_export($expected, true) . ', got ' . var_export($actual, true) . ')',
        );
    }
}

/** @param callable(): mixed $callback */
function gwAssertRuleCode(callable $callback, string $expectedCode, array $expectedState, string $message): void
{
    try {
        $callback();
    } catch (GuessWhoRuleException $error) {
        gwAssertSame($expectedCode, $error->ruleCode(), $message . ' [wrong rule code]');
        gwAssertTrue($error instanceof InvalidArgumentException, 'GuessWhoRuleException must extend InvalidArgumentException');
        return;
    }

    throw new RuntimeException($message . ' [no GuessWhoRuleException thrown]');
}

/** @return array<string, mixed> */
function gwJsonRoundTrip(array $state): array
{
    $json = json_encode($state, JSON_THROW_ON_ERROR);
    $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
    gwAssertTrue(is_array($decoded), 'JSON state decodes as an array');

    return $decoded;
}

// --- Autoloaded domain and catalogue ----------------------------------------
foreach ([
    GuessWhoGame::class,
    CharacterRoster::class,
    QuestionCatalogue::class,
    HairColorQuestion::class,
    HairStyleQuestion::class,
    EyeColorQuestion::class,
    AccessoryQuestion::class,
    FacialHairQuestion::class,
    Turn::class,
    GuessWhoRuleException::class,
] as $class) {
    gwAssertTrue(class_exists($class), $class . ' autoloads');
}
gwAssertTrue(enum_exists(SeatColor::class), SeatColor::class . ' autoloads');
gwAssertSame(SeatColor::Blue, SeatColor::Red->opponent(), 'red opponent is blue');
gwAssertSame(SeatColor::Red, SeatColor::Blue->opponent(), 'blue opponent is red');

$roster = CharacterRoster::standard();
$characters = $roster->all();
$catalogue = QuestionCatalogue::standard();
$questions = $catalogue->all();
gwAssertSame(24, count($characters), 'standard roster has 24 characters');
gwAssertSame(17, count($questions), 'catalogue covers every contracted trait value');
gwAssertSame(24, count(array_unique(array_map(static fn ($character): string => $character->id, $characters))), 'ids are unique');
gwAssertSame(24, count(array_unique(array_map(static fn ($character): string => $character->name, $characters))), 'names are unique');

$questionIds = array_map(static fn ($question): string => $question->id, $questions);
foreach ([
    'hair-color-black', 'hair-color-brown', 'hair-color-blond', 'hair-color-red', 'hair-color-white',
    'hair-style-short', 'hair-style-long', 'hair-style-curly', 'hair-style-bald',
    'eye-color-brown', 'eye-color-blue', 'eye-color-green',
    'glasses', 'hat', 'earrings', 'beard', 'moustache',
] as $questionId) {
    gwAssertTrue(in_array($questionId, $questionIds, true), 'catalogue includes ' . $questionId);
}
gwAssertFalse(in_array('skin-tone', $questionIds, true), 'skin tone has no question');
gwAssertSame('Is your person bald?', $catalogue->get('hair-style-bald')->label, 'bald question uses plain player-facing wording');

foreach ($questions as $question) {
    $matches = count(array_filter($characters, static fn ($character): bool => $question->matches($character)));
    gwAssertTrue($matches >= 3 && $matches <= 14, $question->id . ' matches between 3 and 14 characters');
    gwAssertTrue(str_ends_with($question->label, '?'), $question->id . ' has a yes/no question label');
}
foreach ($characters as $character) {
    if ($character->hairStyle === 'bald') {
        foreach (['black', 'brown', 'blond', 'red', 'white'] as $hairColor) {
            gwAssertFalse($catalogue->get('hair-color-' . $hairColor)->matches($character), 'bald characters answer no to hair colors');
        }
    }
}
for ($left = 0; $left < count($characters); $left++) {
    for ($right = $left + 1; $right < count($characters); $right++) {
        $separated = false;
        foreach ($questions as $question) {
            if ($question->matches($characters[$left]) !== $question->matches($characters[$right])) {
                $separated = true;
                break;
            }
        }
        gwAssertTrue($separated, $characters[$left]->id . ' and ' . $characters[$right]->id . ' are distinguishable');
    }
}

$characterArray = $roster->get('arlo-finch')->toArray();
gwAssertSame(
    ['id', 'name', 'hair_color', 'hair_style', 'eye_color', 'glasses', 'hat', 'beard', 'moustache', 'earrings', 'skin_tone'],
    array_keys($characterArray),
    'character serialization uses the contract keys',
);
$sampleQuestion = $catalogue->get('glasses');
gwAssertSame(['id', 'category', 'label'], array_keys($sampleQuestion->toArray()), 'question serialization uses the contract keys');

// --- Questions, turns, and derived boards -----------------------------------
$game = GuessWhoGame::start('arlo-finch', 'briar-vale');
gwAssertSame(SeatColor::Red, $game->sideToMove(), 'red moves first');
gwAssertSame(0, $game->ply(), 'initial ply is zero');
gwAssertSame(24, count($game->remainingFor(SeatColor::Red)), 'red starts with the complete roster');
gwAssertSame(24, count($game->remainingFor(SeatColor::Blue)), 'blue starts with the complete roster');

$redTurn = $game->ask(SeatColor::Red, 'glasses');
gwAssertSame(true, $redTurn->answer, 'question is answered from blue secret truthfully');
gwAssertSame(1, $redTurn->ply, 'first turn has ply one');
gwAssertSame('question', $redTurn->type, 'asking records a question turn');
gwAssertSame(SeatColor::Blue, $game->sideToMove(), 'asking passes the turn');
gwAssertSame(12, count($game->remainingFor(SeatColor::Red)), 'red board is narrowed by red answer');
gwAssertSame(24, count($game->remainingFor(SeatColor::Blue)), 'red question does not narrow blue board');
gwAssertTrue(in_array('briar-vale', $game->remainingFor(SeatColor::Red), true), 'blue secret remains on red board');

$blueTurn = $game->ask(SeatColor::Blue, 'glasses');
gwAssertSame(false, $blueTurn->answer, 'both seats may ask the same catalogue question');
gwAssertSame(12, count($game->remainingFor(SeatColor::Blue)), 'blue board is independently narrowed');
gwAssertTrue(in_array('arlo-finch', $game->remainingFor(SeatColor::Blue), true), 'red secret remains on blue board');
gwAssertSame(2, count($game->turns()), 'both answered questions are recorded');
gwAssertSame($redTurn->toArray(), Turn::fromArray($redTurn->toArray())->toArray(), 'turn serialization round-trips');

$inProgressState = $game->toState();
$restored = GuessWhoGame::fromState(gwJsonRoundTrip($inProgressState));
gwAssertSame($inProgressState, $restored->toState(), 'in-progress game round-trips through JSON');
gwAssertSame($game->remainingFor(SeatColor::Red), $restored->remainingFor(SeatColor::Red), 'remaining board is derived after restore');

// --- Every rejected action preserves state ---------------------------------
$notTurnGame = GuessWhoGame::start('arlo-finch', 'briar-vale');
$before = $notTurnGame->toState();
gwAssertRuleCode(static fn () => $notTurnGame->ask(SeatColor::Blue, 'glasses'), 'not_your_turn', $before, 'out-of-turn question is rejected');
gwAssertSame($before, $notTurnGame->toState(), 'not_your_turn leaves state unchanged');

$unknownQuestionGame = GuessWhoGame::start('arlo-finch', 'briar-vale');
$before = $unknownQuestionGame->toState();
gwAssertRuleCode(static fn () => $unknownQuestionGame->ask(SeatColor::Red, 'skin-tone-light'), 'unknown_question', $before, 'unknown question is rejected');
gwAssertSame($before, $unknownQuestionGame->toState(), 'unknown_question leaves state unchanged');

$repeatGame = GuessWhoGame::start('arlo-finch', 'briar-vale');
$repeatGame->ask(SeatColor::Red, 'glasses');
$repeatGame->ask(SeatColor::Blue, 'glasses');
$before = $repeatGame->toState();
gwAssertRuleCode(static fn () => $repeatGame->ask(SeatColor::Red, 'glasses'), 'question_already_asked', $before, 'a seat cannot repeat its question');
gwAssertSame($before, $repeatGame->toState(), 'question_already_asked leaves state unchanged');

$unknownCharacterGame = GuessWhoGame::start('arlo-finch', 'briar-vale');
$before = $unknownCharacterGame->toState();
gwAssertRuleCode(static fn () => $unknownCharacterGame->guess(SeatColor::Red, 'missing-person'), 'unknown_character', $before, 'unknown character is rejected');
gwAssertSame($before, $unknownCharacterGame->toState(), 'unknown_character leaves state unchanged');

$eliminatedGame = GuessWhoGame::start('arlo-finch', 'briar-vale');
$eliminatedGame->ask(SeatColor::Red, 'hair-color-black');
$eliminatedGame->ask(SeatColor::Blue, 'hair-color-black');
$before = $eliminatedGame->toState();
gwAssertRuleCode(static fn () => $eliminatedGame->guess(SeatColor::Red, 'arlo-finch'), 'character_eliminated', $before, 'eliminated character cannot be guessed');
gwAssertSame($before, $eliminatedGame->toState(), 'character_eliminated leaves state unchanged and does not use turn');

// --- Correct guess, wrong guess, resignation, and finished rule -------------
$correctGame = GuessWhoGame::start('arlo-finch', 'briar-vale');
$correctTurn = $correctGame->guess(SeatColor::Red, 'briar-vale');
gwAssertTrue($correctTurn->answer, 'correct guess turn records true');
gwAssertTrue($correctGame->isFinished(), 'correct guess finishes game');
gwAssertSame(SeatColor::Red, $correctGame->winner(), 'guesser wins a correct guess');
gwAssertSame('correct_guess', $correctGame->termination(), 'correct guess termination is recorded');
$correctState = $correctGame->toState();
gwAssertSame($correctState, GuessWhoGame::fromState(gwJsonRoundTrip($correctState))->toState(), 'finished game round-trips through JSON');
$before = $correctGame->toState();
gwAssertRuleCode(static fn () => $correctGame->ask(SeatColor::Blue, 'hat'), 'game_finished', $before, 'finished game rejects actions');
gwAssertSame($before, $correctGame->toState(), 'game_finished leaves state unchanged');

$wrongGame = GuessWhoGame::start('arlo-finch', 'briar-vale');
$wrongTurn = $wrongGame->guess(SeatColor::Red, 'cora-mirth');
gwAssertFalse($wrongTurn->answer, 'wrong guess turn records false');
gwAssertSame(SeatColor::Blue, $wrongGame->winner(), 'opponent wins a wrong guess');
gwAssertSame('wrong_guess', $wrongGame->termination(), 'wrong guess termination is recorded');

$resignedGame = GuessWhoGame::start('arlo-finch', 'briar-vale');
$resignedGame->resign(SeatColor::Blue);
gwAssertTrue($resignedGame->isFinished(), 'out-of-turn resignation finishes game');
gwAssertSame(SeatColor::Red, $resignedGame->winner(), 'opponent wins a resignation');
gwAssertSame('resignation', $resignedGame->termination(), 'resignation termination is recorded');

$dealt = GuessWhoGame::deal();
gwAssertFalse(
    $dealt->secretFor(SeatColor::Red)->id === $dealt->secretFor(SeatColor::Blue)->id,
    'deal selects distinct secret characters',
);

fwrite(STDOUT, "Guess Who rules: ok\n");
