#!/usr/bin/env php
<?php

declare(strict_types=1);

use Wowie\Api\ApiException;
use Wowie\Api\Backgammon\BackgammonRepository;
use Wowie\Api\Backgammon\DiceRoller;

require_once __DIR__ . '/../api/bootstrap.php';

final class BackgammonTestPdo extends PDO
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

final class ScriptedBackgammonDiceRoller implements DiceRoller
{
    private int $offset = 0;

    /** @param list<int> $dice */
    public function __construct(private readonly array $dice)
    {
    }

    public function rollDie(): int
    {
        if (!array_key_exists($this->offset, $this->dice)) {
            throw new RuntimeException('The scripted dice roller is exhausted.');
        }

        return $this->dice[$this->offset++];
    }
}

function assertBackgammonSame(mixed $expected, mixed $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new RuntimeException($message . ': expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
}

function assertBackgammonTrue(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

/** @param callable(): mixed $operation */
function assertBackgammonError(callable $operation, int $status, string $code, string $message, ?string $rule = null): void
{
    try {
        $operation();
    } catch (ApiException $error) {
        assertBackgammonSame($status, $error->status, $message . ' [status]');
        assertBackgammonSame($code, $error->errorCode, $message . ' [code]');
        if ($rule !== null) {
            assertBackgammonSame($rule, $error->details['rule'] ?? null, $message . ' [rule]');
        }
        return;
    }

    throw new RuntimeException($message . ' [no ApiException thrown]');
}

function backgammonIdentity(string $id, string $name): array
{
    return ['guest_profile' => ['id' => $id, 'display_name' => $name], 'user' => null];
}

function createBackgammonSchema(PDO $pdo): void
{
    $pdo->exec(<<<'SQL'
        CREATE TABLE backgammon_games (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            public_id TEXT NOT NULL UNIQUE,
            status TEXT NOT NULL DEFAULT 'waiting',
            state TEXT,
            state_version INTEGER NOT NULL DEFAULT 0,
            winner_color TEXT,
            termination TEXT,
            win_type TEXT,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            finished_at TEXT
        );
        CREATE TABLE backgammon_game_players (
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
        CREATE TABLE backgammon_game_links (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            game_id INTEGER NOT NULL,
            token_hash TEXT NOT NULL UNIQUE,
            seat_color TEXT,
            created_by_player_id INTEGER,
            claimed_by_player_id INTEGER,
            claimed_at TEXT,
            expires_at TEXT,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        );
        CREATE TABLE backgammon_game_turns (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            game_id INTEGER NOT NULL,
            turn_number INTEGER NOT NULL,
            color TEXT NOT NULL,
            turn TEXT NOT NULL,
            played_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE (game_id, turn_number)
        );
    SQL);
}

/** @return array<string, mixed> */
function playBackgammonSteps(
    BackgammonRepository $repository,
    string $gameId,
    array $identity,
    array $game,
): array {
    while (($game['legal_steps'] ?? []) !== []) {
        $step = $game['legal_steps'][0];
        $game = $repository->submitAction($gameId, [
            'type' => 'move',
            'expected_version' => $game['state_version'],
            'from' => $step['from'],
            'to' => $step['to'],
            'die' => $step['die'],
        ], $identity);
    }

    return $game;
}

$pdo = new BackgammonTestPdo();
createBackgammonSchema($pdo);
$repository = new BackgammonRepository($pdo, new ScriptedBackgammonDiceRoller([6, 1, 3, 2]));
$white = backgammonIdentity('00000000-0000-4000-8000-000000000001', 'White Player');
$black = backgammonIdentity('00000000-0000-4000-8000-000000000002', 'Black Player');
$visitor = backgammonIdentity('00000000-0000-4000-8000-000000000003', 'Visitor');
$newWhite = backgammonIdentity('00000000-0000-4000-8000-000000000004', 'Recovered White');

$created = $repository->createGame(['creator_color' => 'white'], $white);
$gameId = $created['id'];
$invite = $created['invite_link'];
$whiteRejoin = $created['rejoin_link'];
foreach (['id', 'status', 'state_version', 'side_to_move', 'phase', 'turn_number', 'opening_roll', 'pip_counts',
    'winner_color', 'termination', 'win_type', 'created_at', 'updated_at', 'finished_at', 'players', 'viewer',
    'can_undo', 'can_end_turn', 'board', 'turn', 'last_turn', 'legal_steps', 'turns'] as $key) {
    assertBackgammonTrue(array_key_exists($key, $created), "created game includes {$key}");
}
assertBackgammonSame('waiting', $created['status'], 'a new game waits for its opponent');
assertBackgammonSame(null, $created['side_to_move'], 'waiting game has no side to move');
assertBackgammonSame(null, $created['phase'], 'waiting game has no phase');
assertBackgammonSame([], $created['legal_steps'], 'waiting game has no legal steps');
assertBackgammonSame('black', $invite['seat_color'], 'invite targets the other color');
assertBackgammonTrue(str_starts_with($invite['url'], '/backgammon/?join='), 'invite uses the browser join URL');
assertBackgammonTrue(str_starts_with($whiteRejoin['url'], '/backgammon/game.php?id='), 'rejoin uses the game URL');

$linkHash = $pdo->query('SELECT token_hash FROM backgammon_game_links LIMIT 1')->fetchColumn();
assertBackgammonSame(hash('sha256', $invite['token']), $linkHash, 'only the invitation token hash is stored');
$rejoinHash = $pdo->query("SELECT recovery_token_hash FROM backgammon_game_players WHERE color = 'white' LIMIT 1")->fetchColumn();
assertBackgammonSame(hash('sha256', $whiteRejoin['token']), $rejoinHash, 'only the rejoin token hash is stored');

assertBackgammonError(
    static fn () => $repository->claimLink($invite['token'], $white),
    409,
    'identity_already_seated',
    'the creator cannot claim the opponent seat',
);
$secondInvite = $repository->createLink($gameId, $white);
assertBackgammonSame('play', $secondInvite['type'], 'new links use the checkers play-link shape');

$claimed = $repository->claimLink($invite['token'], $black);
$blackRejoin = $claimed['rejoin_link'];
assertBackgammonSame('active', $claimed['status'], 'claiming activates the game');
assertBackgammonSame(1, $claimed['state_version'], 'claiming increments the version once');
assertBackgammonSame(['white' => 6, 'black' => 1], $claimed['opening_roll'], 'the server roller supplies the opening roll');
assertBackgammonSame('white', $claimed['side_to_move'], 'the higher opening die moves first');
assertBackgammonSame('move', $claimed['phase'], 'opening dice begin the move phase');
assertBackgammonSame('black', $claimed['viewer']['seat_color'], 'claim response controls the claimed seat');
assertBackgammonSame([], $claimed['legal_steps'], 'the opponent cannot see the current player legal steps');
assertBackgammonTrue($repository->findGame($gameId, $white)['legal_steps'] !== [], 'the current player receives legal steps');
assertBackgammonSame([], $repository->findGame($gameId, $visitor)['legal_steps'], 'an unseated watcher receives no legal steps');
assertBackgammonError(static fn () => $repository->claimLink($invite['token'], $visitor), 409, 'link_already_claimed', 'an invite is single use');
assertBackgammonError(static fn () => $repository->claimLink($secondInvite['token'], $visitor), 409, 'game_not_active', 'waiting-game invites close after activation');

assertBackgammonError(
    static fn () => $repository->submitAction($gameId, ['type' => 'move'], $white),
    422,
    'validation_failed',
    'expected_version is required for moves',
);
assertBackgammonError(
    static fn () => $repository->submitAction($gameId, ['type' => 'move', 'expected_version' => '1'], $white),
    422,
    'validation_failed',
    'expected_version must be an integer',
);
assertBackgammonError(
    static fn () => $repository->submitAction($gameId, [
        'type' => 'move', 'expected_version' => 0, 'from' => 24, 'to' => 18, 'die' => 6,
    ], $white),
    409,
    'state_conflict',
    'a stale version is rejected before move parsing',
);
assertBackgammonSame(1, $repository->findGame($gameId, $white)['state_version'], 'rejected versions do not change the game');
assertBackgammonError(
    static fn () => $repository->submitAction($gameId, ['type' => 'roll', 'expected_version' => 1, 'dice' => [6, 6]], $white),
    422,
    'illegal_move',
    'rolling in the move phase is refused',
    'wrong_phase',
);
assertBackgammonError(
    static fn () => $repository->submitAction($gameId, [
        'type' => 'move', 'expected_version' => 1, 'from' => 1, 'to' => 2, 'die' => 6,
    ], $black),
    409,
    'not_your_turn',
    'the opponent cannot move out of turn',
);
assertBackgammonError(
    static fn () => $repository->submitAction($gameId, [
        'type' => 'move', 'expected_version' => 1, 'from' => 1, 'to' => 2, 'die' => 6,
    ], $visitor),
    403,
    'seat_required',
    'a watcher cannot act',
);
assertBackgammonError(
    static fn () => $repository->submitAction($gameId, [
        'type' => 'move', 'expected_version' => 1, 'from' => 1, 'to' => 2, 'die' => 6,
    ], $white),
    422,
    'illegal_move',
    'an illegal step is refused',
    'illegal_step',
);

$whiteView = $repository->findGame($gameId, $white);
$firstStep = $whiteView['legal_steps'][0];
$afterMove = $repository->submitAction($gameId, [
    'type' => 'move',
    'expected_version' => $whiteView['state_version'],
    'from' => $firstStep['from'],
    'to' => $firstStep['to'],
    'die' => $firstStep['die'],
], $white);
assertBackgammonSame(true, $afterMove['can_undo'], 'a step can be undone during its turn');
$afterUndo = $repository->submitAction($gameId, [
    'type' => 'undo',
    'expected_version' => $afterMove['state_version'],
], $white);
assertBackgammonSame($whiteView['board'], $afterUndo['board'], 'undo restores the board');
assertBackgammonSame(false, $afterUndo['can_undo'], 'undo removes the pending step');

$afterMoveAgain = $repository->submitAction($gameId, [
    'type' => 'move',
    'expected_version' => $afterUndo['state_version'],
    'from' => $firstStep['from'],
    'to' => $firstStep['to'],
    'die' => $firstStep['die'],
], $white);
$readyToEnd = playBackgammonSteps($repository, $gameId, $white, $afterMoveAgain);
assertBackgammonSame(true, $readyToEnd['can_end_turn'], 'a fully played turn can end');
$ended = $repository->submitAction($gameId, [
    'type' => 'end_turn',
    'expected_version' => $readyToEnd['state_version'],
], $white);
assertBackgammonSame(1, $ended['turn_number'], 'ending records the first completed turn');
assertBackgammonSame(1, count($ended['turns']), 'the completed turn is returned once');
assertBackgammonSame(1, (int) $pdo->query('SELECT COUNT(*) FROM backgammon_game_turns')->fetchColumn(), 'the completed turn is stored once');
assertBackgammonSame('roll', $ended['phase'], 'the opponent begins in the roll phase');

$rolled = $repository->submitAction($gameId, [
    'type' => 'roll',
    'expected_version' => $ended['state_version'],
    'dice' => [6, 6],
], $black);
assertBackgammonSame([3, 2], $rolled['turn']['dice'], 'client dice are ignored in favor of the server roller');
assertBackgammonSame(1, (int) $pdo->query('SELECT COUNT(*) FROM backgammon_game_turns')->fetchColumn(), 'rolling a playable turn does not duplicate history');
$blackReadyToEnd = playBackgammonSteps($repository, $gameId, $black, $rolled);
$blackEnded = $repository->submitAction($gameId, [
    'type' => 'end_turn',
    'expected_version' => $blackReadyToEnd['state_version'],
], $black);
assertBackgammonSame([1, 2], array_column($blackEnded['turns'], 'number'), 'completed turns are returned oldest first');
assertBackgammonSame(2, (int) $pdo->query('SELECT COUNT(*) FROM backgammon_game_turns')->fetchColumn(), 'each completed turn is stored exactly once');

$wrongGameId = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';
assertBackgammonError(
    static fn () => $repository->rejoinSeat($whiteRejoin['token'], $newWhite, $wrongGameId),
    409,
    'rejoin_game_mismatch',
    'a rejoin token is bound to its game',
);
$rejoined = $repository->rejoinSeat($whiteRejoin['token'], $newWhite, $gameId);
assertBackgammonSame('white', $rejoined['viewer']['seat_color'], 'rejoin restores the original seat for a new identity');
assertBackgammonError(
    static fn () => $repository->submitAction($gameId, ['type' => 'resign'], $white),
    403,
    'seat_required',
    'the previous identity loses its seat after rejoin',
);
$repository->updateGuestProfileSeatDisplayName((string) $newWhite['guest_profile']['id'], 'Renamed White');
$renamed = $repository->findGame($gameId, $newWhite);
assertBackgammonSame('Renamed White', $renamed['players'][0]['display_name'], 'profile updates propagate to occupied seats');

$listed = $repository->listGamesForIdentity($newWhite);
assertBackgammonSame(1, count($listed), 'a seated identity can list its games');
assertBackgammonSame(false, array_key_exists('legal_steps', $listed[0]), 'list items omit legal steps');
assertBackgammonSame(false, array_key_exists('turns', $listed[0]), 'list items omit turn history');
$unchanged = $repository->findGame($gameId, $visitor, $renamed['state_version']);
foreach (['board', 'turn', 'last_turn', 'legal_steps', 'turns'] as $omittedKey) {
    assertBackgammonSame(false, array_key_exists($omittedKey, $unchanged), "matching since_version omits {$omittedKey}");
}

$finished = $repository->submitAction($gameId, ['type' => 'resign'], $newWhite);
assertBackgammonSame('finished', $finished['status'], 'resigning finishes the game without expected_version');
assertBackgammonSame('black', $finished['winner_color'], 'resigning awards the opponent the game');
assertBackgammonSame('resigned', $finished['termination'], 'resignation stores the schema termination value');
assertBackgammonSame('single', $finished['win_type'], 'resignation stores a single win');
assertBackgammonTrue($finished['finished_at'] !== null, 'a finished game stores its finish time');
assertBackgammonError(
    static fn () => $repository->submitAction($gameId, ['type' => 'resign'], $black),
    409,
    'game_not_active',
    'finished games refuse further actions',
);

$expiredOwner = backgammonIdentity('00000000-0000-4000-8000-000000000005', 'Expired Owner');
$expiredGuest = backgammonIdentity('00000000-0000-4000-8000-000000000006', 'Expired Guest');
$expiredGame = $repository->createGame(['creator_color' => 'white'], $expiredOwner);
$expire = $pdo->prepare("UPDATE backgammon_game_links SET expires_at = '2000-01-01T00:00:00+00:00' WHERE token_hash = :hash");
$expire->execute(['hash' => hash('sha256', $expiredGame['invite_link']['token'])]);
assertBackgammonError(
    static fn () => $repository->claimLink($expiredGame['invite_link']['token'], $expiredGuest),
    410,
    'link_expired',
    'expired invitations are refused',
);

$passWhite = backgammonIdentity('00000000-0000-4000-8000-000000000007', 'Pass White');
$passBlack = backgammonIdentity('00000000-0000-4000-8000-000000000008', 'Pass Black');
$passRepository = new BackgammonRepository($pdo, new ScriptedBackgammonDiceRoller([6, 1, 1, 2]));
$passCreated = $passRepository->createGame(['creator_color' => 'white'], $passWhite);
$passClaimed = $passRepository->claimLink($passCreated['invite_link']['token'], $passBlack);
$passState = [
    'board' => [
        'points' => [
            ['point' => 1, 'color' => 'white', 'count' => 2],
            ['point' => 2, 'color' => 'white', 'count' => 2],
            ['point' => 3, 'color' => 'white', 'count' => 11],
        ],
        'bar' => ['white' => 0, 'black' => 15],
        'off' => ['white' => 0, 'black' => 0],
    ],
    'side_to_move' => 'black',
    'phase' => 'roll',
    'opening_roll' => ['white' => 6, 'black' => 1],
    'turn' => null,
    'turn_number' => 0,
    'last_turn' => null,
    'winner' => null,
    'termination' => null,
    'win_type' => null,
];
$setPassState = $pdo->prepare('UPDATE backgammon_games SET state = :state, state_version = 1 WHERE public_id = :public_id');
$setPassState->execute(['state' => json_encode($passState, JSON_THROW_ON_ERROR), 'public_id' => $passCreated['id']]);
$passed = $passRepository->submitAction($passCreated['id'], [
    'type' => 'roll',
    'expected_version' => 1,
], $passBlack);
assertBackgammonSame(1, $passed['turn_number'], 'a blocked roll completes a passed turn');
assertBackgammonSame(true, $passed['last_turn']['passed'], 'the completed history marks a passed turn');
assertBackgammonSame(1, count($passed['turns']), 'the passed turn is returned once');
$passTurnCount = $pdo->prepare(<<<'SQL'
    SELECT COUNT(*)
    FROM backgammon_game_turns t
    JOIN backgammon_games g ON g.id = t.game_id
    WHERE g.public_id = :public_id
SQL);
$passTurnCount->execute(['public_id' => $passCreated['id']]);
assertBackgammonSame(1, (int) $passTurnCount->fetchColumn(), 'the passed turn is stored once');
assertBackgammonSame('white', $passed['side_to_move'], 'a pass advances to the opponent');
assertBackgammonSame('roll', $passed['phase'], 'a pass leaves the opponent ready to roll');

assertBackgammonTrue(is_string($blackRejoin['token']) && $blackRejoin['token'] !== '', 'claimed seats receive a rejoin token');
fwrite(STDOUT, "Backgammon multiplayer repository regressions passed.\n");
