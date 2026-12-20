#!/usr/bin/env php
<?php

declare(strict_types=1);

use Wowie\Api\ApiException;
use Wowie\Api\Checkers\CheckersRepository;

require_once __DIR__ . '/../api/bootstrap.php';

final class CheckersTestPdo extends PDO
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

function assertCheckersSame(mixed $expected, mixed $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new RuntimeException($message . ': expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
}

function assertCheckersTrue(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

/** @param callable(): mixed $operation */
function assertCheckersError(callable $operation, int $status, string $code, string $message): void
{
    try {
        $operation();
    } catch (ApiException $error) {
        assertCheckersSame($status, $error->status, $message . ' [status]');
        assertCheckersSame($code, $error->errorCode, $message . ' [code]');
        return;
    }

    throw new RuntimeException($message . ' [no ApiException thrown]');
}

function checkersIdentity(string $id, string $name): array
{
    return ['guest_profile' => ['id' => $id, 'display_name' => $name], 'user' => null];
}

function createCheckersSchema(PDO $pdo): void
{
    $pdo->exec(<<<'SQL'
        CREATE TABLE checkers_games (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            public_id TEXT NOT NULL UNIQUE,
            status TEXT NOT NULL,
            state TEXT NOT NULL,
            state_version INTEGER NOT NULL DEFAULT 0,
            winner_color TEXT,
            termination TEXT,
            black_clock_ms INTEGER NOT NULL DEFAULT 0,
            red_clock_ms INTEGER NOT NULL DEFAULT 0,
            clock_turn_started_at TEXT,
            takeback_color TEXT,
            takeback_requested_at TEXT,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            finished_at TEXT
        );
        CREATE TABLE checkers_game_players (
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
        CREATE TABLE checkers_game_links (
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
        CREATE TABLE checkers_game_moves (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            game_id INTEGER NOT NULL,
            ply INTEGER NOT NULL,
            color TEXT NOT NULL,
            move TEXT NOT NULL,
            state_before TEXT NOT NULL,
            played_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE (game_id, ply)
        );
    SQL);
}

$pdo = new CheckersTestPdo();
createCheckersSchema($pdo);
$repository = new CheckersRepository($pdo);
$black = checkersIdentity('00000000-0000-4000-8000-000000000001', 'Black Player');
$red = checkersIdentity('00000000-0000-4000-8000-000000000002', 'Red Player');
$spectator = checkersIdentity('00000000-0000-4000-8000-000000000003', 'Spectator');
$newBlack = checkersIdentity('00000000-0000-4000-8000-000000000004', 'Recovered Black');

$created = $repository->createGame(['creator_color' => 'black'], $black);
$gameId = $created['id'];
$invite = $created['invite_link'];
$blackRejoin = $created['rejoin_link'];
assertCheckersSame('waiting', $created['status'], 'new online game waits for an opponent');
assertCheckersSame(0, $created['state_version'], 'new game starts at state version zero');
assertCheckersSame('red', $invite['seat_color'], 'initial play link targets the open red seat');
assertCheckersSame(false, $created['clock']['running_color'] !== null, 'clock is stopped while waiting');
assertCheckersSame([], $created['legal_moves'], 'waiting game does not expose playable moves');

assertCheckersError(
    static fn () => $repository->claimLink($invite['token'], $black),
    409,
    'identity_already_seated',
    'one identity cannot occupy both seats',
);
assertCheckersError(static fn () => $repository->submitMove($gameId, ['path' => ['c3', 'd4']], $spectator), 403, 'seat_required', 'spectator cannot move');
assertCheckersError(static fn () => $repository->resign($gameId, $spectator), 403, 'seat_required', 'spectator cannot resign');
assertCheckersError(static fn () => $repository->requestTakeback($gameId, $spectator), 403, 'seat_required', 'spectator cannot request takeback');
assertCheckersError(static fn () => $repository->cancelTakeback($gameId, $spectator), 403, 'seat_required', 'spectator cannot cancel takeback');

$claimed = $repository->claimLink($invite['token'], $red);
$redRejoin = $claimed['rejoin_link'];
assertCheckersSame('active', $claimed['status'], 'claiming the play link activates the game');
assertCheckersSame(1, $claimed['state_version'], 'claiming a seat increments state version');
assertCheckersSame('black', $claimed['clock']['running_color'], 'black clock starts when the second seat is claimed');
assertCheckersSame('red', $claimed['viewer']['seat_color'], 'claim response belongs to the claimed red seat');
assertCheckersError(static fn () => $repository->claimLink($invite['token'], $spectator), 409, 'link_already_claimed', 'play links are single use');

$spectateLink = $repository->createLink($gameId, ['type' => 'spectate'], $black);
$spectated = $repository->claimLink($spectateLink['token'], $spectator);
assertCheckersSame(false, $spectated['viewer']['owns_seat'], 'spectate link never grants a seat');
assertCheckersSame(false, array_key_exists('rejoin_link', $spectated), 'spectate link does not return a rejoin token');
assertCheckersSame($spectated['state_version'], $repository->claimLink($spectateLink['token'], $spectator)['state_version'], 'spectate link is reusable');
assertCheckersError(static fn () => $repository->createLink($gameId, ['type' => 'play'], $black), 409, 'seat_unavailable', 'play link requires an open seat');

$blackView = $repository->findGame($gameId, $black);
assertCheckersTrue($blackView['legal_moves'] !== [], 'only black receives legal moves on black turn');
assertCheckersSame([], $repository->findGame($gameId, $red)['legal_moves'], 'red receives no legal moves on black turn');
$blackPath = $blackView['legal_moves'][0]['path'];
$afterBlack = $repository->submitMove($gameId, ['path' => $blackPath, 'expected_version' => 1], $black);
assertCheckersSame(2, $afterBlack['state_version'], 'first move increments state version');
assertCheckersSame(1, $afterBlack['current_ply'], 'first move is persisted');
assertCheckersSame('red', $afterBlack['side_to_move'], 'turn alternates to red');
$positionAfterBlack = $afterBlack['board'];

assertCheckersError(static fn () => $repository->submitMove($gameId, ['path' => $blackPath], $black), 409, 'not_your_turn', 'out of turn move is refused');
assertCheckersSame(2, $repository->findGame($gameId, $black)['state_version'], 'out of turn move leaves stored state unchanged');
assertCheckersError(static fn () => $repository->submitMove($gameId, ['path' => ['a1', 'b2'], 'expected_version' => 2], $red), 422, 'illegal_move', 'illegal path is refused');
assertCheckersSame(2, $repository->findGame($gameId, $red)['state_version'], 'illegal move leaves stored state unchanged');
assertCheckersError(static fn () => $repository->submitMove($gameId, ['path' => ['a1', 'b2'], 'expected_version' => 1], $red), 409, 'state_conflict', 'stale expected version is refused before move parsing');

$redView = $repository->findGame($gameId, $red);
assertCheckersTrue($redView['legal_moves'] !== [], 'red receives legal moves on red turn');
$afterRed = $repository->submitMove($gameId, ['path' => $redView['legal_moves'][0]['path'], 'expected_version' => 2], $red);
assertCheckersSame(2, $afterRed['current_ply'], 'second move is persisted');
assertCheckersSame(3, $afterRed['state_version'], 'second move increments state version');

$requested = $repository->requestTakeback($gameId, $black);
assertCheckersSame(true, $requested['takeback']['pending'], 'first takeback call creates a request');
assertCheckersSame('black', $requested['takeback']['requested_by_color'], 'request identifies the requesting color');
assertCheckersSame(4, $requested['state_version'], 'takeback request increments state version');
$cancelled = $repository->cancelTakeback($gameId, $red);
assertCheckersSame(false, $cancelled['takeback']['pending'], 'opponent can decline a takeback');
assertCheckersSame(5, $cancelled['state_version'], 'declining takeback increments state version');
$repository->requestTakeback($gameId, $black);
$rolledBack = $repository->requestTakeback($gameId, $red);
assertCheckersSame(1, $rolledBack['current_ply'], 'opponent acceptance removes the latest ply');
assertCheckersSame('red', $rolledBack['side_to_move'], 'accepted takeback restores the exact side to move');
assertCheckersSame($positionAfterBlack, $rolledBack['board'], 'accepted takeback restores the exact previous board');
assertCheckersSame(false, $rolledBack['takeback']['pending'], 'accepted takeback clears the request');
assertCheckersSame('red', $rolledBack['clock']['running_color'], 'takeback restarts the restored current turn clock');
assertCheckersSame(7, $rolledBack['state_version'], 'request and acceptance each increment state version');

$wrongGameId = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';
assertCheckersError(static fn () => $repository->rejoinSeat($blackRejoin['token'], $newBlack, $wrongGameId), 409, 'rejoin_game_mismatch', 'rejoin token is bound to its game');
$rejoined = $repository->rejoinSeat($blackRejoin['token'], $newBlack, $gameId);
assertCheckersSame('black', $rejoined['viewer']['seat_color'], 'rejoin token restores its original seat');
assertCheckersSame(8, $rejoined['state_version'], 'rejoin increments state version');
assertCheckersError(static fn () => $repository->resign($gameId, $black), 403, 'seat_required', 'old identity loses control after rejoin');

$unchanged = $repository->findGame($gameId, $spectator, 8);
foreach (['board', 'moves', 'last_move', 'legal_moves'] as $omittedKey) {
    assertCheckersSame(false, array_key_exists($omittedKey, $unchanged), "matching since_version omits {$omittedKey}");
}
$list = $repository->listGamesForIdentity($newBlack);
assertCheckersSame(1, count($list), 'rejoined identity can list its game');
assertCheckersSame(false, array_key_exists('moves', $list[0]), 'list omits move history');
assertCheckersSame(false, array_key_exists('legal_moves', $list[0]), 'list omits legal moves');

$finished = $repository->resign($gameId, $newBlack);
assertCheckersSame('finished', $finished['status'], 'resignation finishes the game');
assertCheckersSame('red', $finished['winner_color'], 'resigning black awards red the game');
assertCheckersSame('resignation', $finished['termination'], 'resignation termination is persisted');
assertCheckersSame(null, $finished['clock']['running_color'], 'clock stops when the game finishes');
assertCheckersError(static fn () => $repository->submitMove($gameId, ['path' => ['a1', 'b2']], $red), 409, 'game_not_active', 'finished game refuses moves');

$second = $repository->createGame([], $spectator);
$revoked = $repository->createLink($second['id'], ['type' => 'spectate'], $spectator);
$statement = $pdo->prepare('UPDATE checkers_game_links SET revoked_at = now() WHERE token_hash = :hash');
$statement->execute(['hash' => hash('sha256', $revoked['token'])]);
assertCheckersError(static fn () => $repository->claimLink($revoked['token'], $red), 409, 'link_revoked', 'revoked link is refused');
$expired = $repository->createLink($second['id'], ['type' => 'spectate', 'expires_in_seconds' => 1], $spectator);
$statement = $pdo->prepare("UPDATE checkers_game_links SET expires_at = '2000-01-01T00:00:00+00:00' WHERE token_hash = :hash");
$statement->execute(['hash' => hash('sha256', $expired['token'])]);
assertCheckersError(static fn () => $repository->claimLink($expired['token'], $red), 410, 'link_expired', 'expired link is refused');

assertCheckersTrue(is_string($redRejoin['token']) && $redRejoin['token'] !== '', 'claimed seat receives a recovery token');
fwrite(STDOUT, "Checkers multiplayer repository regressions passed.\n");
