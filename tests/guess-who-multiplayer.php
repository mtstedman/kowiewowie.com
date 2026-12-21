#!/usr/bin/env php
<?php

declare(strict_types=1);

use Wowie\Api\ApiException;
use Wowie\Api\GuessWho\GuessWhoRepository;

require_once __DIR__ . '/../api/bootstrap.php';

final class GuessWhoTestPdo extends PDO
{
    public function __construct()
    {
        parent::__construct('sqlite::memory:');
        $this->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->sqliteCreateFunction('now', static fn (): string => gmdate('Y-m-d\TH:i:s.uP'));
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $query = preg_replace('/\s+FOR UPDATE(?:\s+OF\s+[a-z_, ]+)?/i', '', $query) ?? $query;
        $query = preg_replace('/CAST\((:[a-z_]+) AS jsonb\)/i', 'CAST($1 AS text)', $query) ?? $query;

        return parent::prepare($query, $options);
    }
}

function assertGuessWhoSame(mixed $expected, mixed $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new RuntimeException($message . ': expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
}

function assertGuessWhoTrue(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

/** @param callable(): mixed $operation */
function assertGuessWhoError(
    callable $operation,
    int $status,
    string $code,
    string $message,
    ?string $rule = null,
): void {
    try {
        $operation();
    } catch (ApiException $error) {
        assertGuessWhoSame($status, $error->status, $message . ' [status]');
        assertGuessWhoSame($code, $error->errorCode, $message . ' [code]');
        if ($rule !== null) {
            assertGuessWhoSame($rule, $error->details['rule'] ?? null, $message . ' [rule]');
        }
        return;
    }

    throw new RuntimeException($message . ' [no ApiException thrown]');
}

function guessWhoIdentity(string $id, string $name): array
{
    return ['guest_profile' => ['id' => $id, 'display_name' => $name], 'user' => null];
}

function createGuessWhoSchema(PDO $pdo): void
{
    $pdo->exec(<<<'SQL'
        CREATE TABLE guess_who_games (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            public_id TEXT NOT NULL UNIQUE,
            status TEXT NOT NULL,
            state TEXT NOT NULL,
            state_version INTEGER NOT NULL DEFAULT 0,
            winner_color TEXT,
            termination TEXT,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            finished_at TEXT
        );
        CREATE TABLE guess_who_game_players (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            game_id INTEGER NOT NULL,
            color TEXT NOT NULL,
            user_id TEXT,
            guest_profile_id TEXT,
            display_name TEXT NOT NULL DEFAULT '',
            recovery_token_hash TEXT UNIQUE,
            joined_at TEXT,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE (game_id, color)
        );
        CREATE TABLE guess_who_game_links (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            game_id INTEGER NOT NULL,
            token_hash TEXT NOT NULL UNIQUE,
            link_type TEXT NOT NULL,
            seat_color TEXT,
            created_by_player_id INTEGER,
            claimed_by_player_id INTEGER,
            claimed_at TEXT,
            expires_at TEXT,
            revoked_at TEXT,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        );
    SQL);
}

$pdo = new GuessWhoTestPdo();
createGuessWhoSchema($pdo);
$repository = new GuessWhoRepository($pdo);
$red = guessWhoIdentity('00000000-0000-4000-8000-000000000101', 'Red Player');
$blue = guessWhoIdentity('00000000-0000-4000-8000-000000000102', 'Blue Player');
$spectator = guessWhoIdentity('00000000-0000-4000-8000-000000000103', 'Spectator');
$newRed = guessWhoIdentity('00000000-0000-4000-8000-000000000104', 'Recovered Red');

$created = $repository->createGame(['creator_color' => 'red'], $red);
$gameId = $created['id'];
$invite = $created['invite_link'];
$redRejoin = $created['rejoin_link'];
$redSecret = $created['secrets']['red'];
assertGuessWhoSame('waiting', $created['status'], 'new game waits for the invite to be claimed');
assertGuessWhoSame(0, $created['state_version'], 'new game starts at version zero');
assertGuessWhoSame('red', $created['viewer']['seat_color'], 'creator controls the requested seat');
assertGuessWhoTrue(is_string($redSecret) && $redSecret !== '', 'creator receives the red secret');
assertGuessWhoSame(null, $created['secrets']['blue'], 'creator cannot see the opponent secret');
assertGuessWhoSame('blue', $invite['seat_color'], 'invite targets the open blue seat');
assertGuessWhoSame(false, array_key_exists('state', $created), 'raw state is never presented');
assertGuessWhoTrue(count($created['characters']) === 24, 'detail includes the standard roster');
assertGuessWhoTrue($created['questions'] !== [], 'detail includes the question catalogue');

$storedInviteHash = $pdo->query('SELECT token_hash FROM guess_who_game_links LIMIT 1')->fetchColumn();
assertGuessWhoSame(hash('sha256', $invite['token']), $storedInviteHash, 'only the invite token hash is stored');
assertGuessWhoTrue($storedInviteHash !== $invite['token'], 'raw invite token is not stored');
assertGuessWhoError(
    static fn () => $repository->askQuestion($gameId, ['question_id' => 'hair-color-black'], $red),
    409,
    'game_not_active',
    'waiting game rejects questions',
);
assertGuessWhoError(
    static fn () => $repository->guessCharacter($gameId, ['character_id' => $redSecret], $spectator),
    403,
    'seat_required',
    'unseated identity cannot act',
);
assertGuessWhoSame(0, $repository->findGame($gameId, $red)['state_version'], 'rejected waiting actions do not change state');

$claimed = $repository->claimLink($invite['token'], $blue);
$blueRejoin = $claimed['rejoin_link'];
$blueSecret = $claimed['secrets']['blue'];
assertGuessWhoSame('active', $claimed['status'], 'claiming the play invite activates the game');
assertGuessWhoSame(1, $claimed['state_version'], 'claiming the seat increments state version');
assertGuessWhoSame(null, $claimed['secrets']['red'], 'blue cannot see the red secret');
assertGuessWhoTrue(is_string($blueSecret) && $blueSecret !== '', 'blue receives its own secret');
assertGuessWhoError(
    static fn () => $repository->claimLink($invite['token'], $spectator),
    409,
    'link_already_claimed',
    'play invites are single use',
);

$spectateLink = $repository->createLink($gameId, ['type' => 'spectate'], $red);
$spectated = $repository->claimLink($spectateLink['token'], $spectator);
assertGuessWhoSame(false, $spectated['viewer']['owns_seat'], 'spectate link grants no seat');
assertGuessWhoSame(['red' => null, 'blue' => null], $spectated['secrets'], 'spectator sees neither secret');
assertGuessWhoSame(false, array_key_exists('rejoin_link', $spectated), 'spectate response contains no recovery token');
assertGuessWhoSame(
    $spectated['state_version'],
    $repository->claimLink($spectateLink['token'], $spectator)['state_version'],
    'spectate links are reusable',
);
assertGuessWhoError(
    static fn () => $repository->createLink($gameId, ['type' => 'play'], $red),
    409,
    'seat_unavailable',
    'no play invite can be made after both seats are claimed',
);

$rejoined = $repository->rejoinSeat($redRejoin['token'], $newRed, $gameId);
assertGuessWhoSame('red', $rejoined['viewer']['seat_color'], 'rejoin restores the same seat to a new identity');
assertGuessWhoSame(2, $rejoined['state_version'], 'rejoin increments state version');
assertGuessWhoSame($redSecret, $rejoined['secrets']['red'], 'rejoined player receives only the restored seat secret');
assertGuessWhoSame(null, $rejoined['secrets']['blue'], 'rejoined player still cannot see the opponent secret');
$repository->updateGuestProfileSeatDisplayName(
    (string) $newRed['guest_profile']['id'],
    'Renamed Red',
);
$renamed = $repository->findGame($gameId, $newRed);
assertGuessWhoSame(3, $renamed['state_version'], 'profile name update increments state version');
assertGuessWhoSame('Renamed Red', $renamed['players'][0]['display_name'], 'profile name update reaches occupied seats');
assertGuessWhoError(
    static fn () => $repository->askQuestion($gameId, ['question_id' => 'hair-color-black'], $red),
    403,
    'seat_required',
    'old identity loses the seat after rejoin',
);

assertGuessWhoError(
    static fn () => $repository->askQuestion($gameId, ['question_id' => 'not-a-question', 'expected_version' => 3], $newRed),
    422,
    'illegal_move',
    'unknown question is a domain rule failure',
    'unknown_question',
);
assertGuessWhoSame(3, $repository->findGame($gameId, $newRed)['state_version'], 'rule failure leaves state unchanged');

$afterRedQuestion = $repository->askQuestion($gameId, [
    'question_id' => 'hair-color-black',
    'expected_version' => 3,
], $newRed);
assertGuessWhoSame(4, $afterRedQuestion['state_version'], 'question increments state version');
assertGuessWhoSame(1, $afterRedQuestion['current_ply'], 'question is stored as the first turn');
assertGuessWhoSame('blue', $afterRedQuestion['side_to_move'], 'turn alternates to blue');
assertGuessWhoSame(null, $afterRedQuestion['secrets']['blue'], 'question response keeps opponent secret hidden');
assertGuessWhoError(
    static fn () => $repository->askQuestion($gameId, ['question_id' => 'eye-color-blue'], $newRed),
    409,
    'not_your_turn',
    'acting twice in a row is rejected',
);
assertGuessWhoSame(4, $repository->findGame($gameId, $newRed)['state_version'], 'out-of-turn action leaves state unchanged');

$afterBlueQuestion = $repository->askQuestion($gameId, [
    'question_id' => 'eye-color-blue',
    'expected_version' => 4,
], $blue);
assertGuessWhoSame(5, $afterBlueQuestion['state_version'], 'opponent question increments version');
assertGuessWhoSame(2, count($afterBlueQuestion['turns']), 'both turns are visible in action response');
assertGuessWhoSame(2, count($repository->findGame($gameId, $newRed)['turns']), 'both identities see the same turn history');
assertGuessWhoSame(2, count($repository->findGame($gameId, $blue)['turns']), 'opponent detail sees the same turn history');
assertGuessWhoError(
    static fn () => $repository->guessCharacter($gameId, ['character_id' => $blueSecret, 'expected_version' => 4], $newRed),
    409,
    'state_conflict',
    'stale expected version is rejected before the guess',
);
assertGuessWhoSame(5, $repository->findGame($gameId, $newRed)['state_version'], 'state conflict leaves state unchanged');

$unchanged = $repository->findGame($gameId, $spectator, 5);
foreach (['characters', 'questions', 'turns', 'remaining', 'secrets'] as $omittedKey) {
    assertGuessWhoSame(false, array_key_exists($omittedKey, $unchanged), "matching since_version omits {$omittedKey}");
}
$list = $repository->listGamesForIdentity($newRed);
assertGuessWhoSame(1, count($list), 'rejoined identity can list the game');
foreach (['characters', 'questions', 'turns', 'remaining', 'secrets'] as $omittedKey) {
    assertGuessWhoSame(false, array_key_exists($omittedKey, $list[0]), "list omits {$omittedKey}");
}

$finished = $repository->guessCharacter($gameId, [
    'character_id' => $blueSecret,
    'expected_version' => 5,
], $newRed);
assertGuessWhoSame('finished', $finished['status'], 'correct guess finishes the game');
assertGuessWhoSame('red', $finished['winner_color'], 'correct guess awards the acting seat');
assertGuessWhoSame('correct_guess', $finished['termination'], 'correct guess termination is persisted');
assertGuessWhoSame($redSecret, $finished['secrets']['red'], 'finished response reveals red secret');
assertGuessWhoSame($blueSecret, $finished['secrets']['blue'], 'finished response reveals blue secret');
$finishedSpectator = $repository->findGame($gameId, $spectator);
assertGuessWhoSame($finished['secrets'], $finishedSpectator['secrets'], 'finished detail reveals both secrets to spectators');
assertGuessWhoError(
    static fn () => $repository->askQuestion($gameId, ['question_id' => 'hair-color-brown'], $blue),
    409,
    'game_not_active',
    'finished game rejects further actions',
);

$second = $repository->createGame(['creator_color' => 'blue'], $spectator);
$secondClaim = $repository->claimLink($second['invite_link']['token'], $blue);
$resigned = $repository->resign($second['id'], $spectator);
assertGuessWhoSame('finished', $resigned['status'], 'resignation finishes an active game');
assertGuessWhoSame('red', $resigned['winner_color'], 'resigning blue awards red the game');
assertGuessWhoSame('resignation', $resigned['termination'], 'resignation termination is persisted');
assertGuessWhoTrue($resigned['secrets']['red'] !== null && $resigned['secrets']['blue'] !== null, 'resignation reveals both dealt secrets');
assertGuessWhoTrue(is_string($blueRejoin['token']) && $blueRejoin['token'] !== '', 'claimed seat receives a recovery token');
assertGuessWhoSame('red', $secondClaim['viewer']['seat_color'], 'second invite claims the opposite seat');

fwrite(STDOUT, "Guess Who multiplayer repository regressions passed.\n");
