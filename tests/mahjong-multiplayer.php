#!/usr/bin/env php
<?php

declare(strict_types=1);

use Wowie\Api\ApiException;
use Wowie\Api\Mahjong\MahjongGame;
use Wowie\Api\Mahjong\MahjongRepository;
use Wowie\Api\Mahjong\RandomSource;
use Wowie\Api\Mahjong\Seat;

require_once __DIR__ . '/../api/bootstrap.php';

final class MahjongTestPdo extends PDO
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

final class LowestMahjongRandomSource implements RandomSource
{
    public function int(int $min, int $max): int
    {
        return $min;
    }
}

function assertMahjongSame(mixed $expected, mixed $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new RuntimeException($message . ': expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
}

function assertMahjongTrue(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

/** @param callable(): mixed $operation */
function assertMahjongError(callable $operation, int $status, string $code, string $message): void
{
    try {
        $operation();
    } catch (ApiException $error) {
        assertMahjongSame($status, $error->status, $message . ' [status]');
        assertMahjongSame($code, $error->errorCode, $message . ' [code]');
        return;
    }

    throw new RuntimeException($message . ' [no ApiException thrown]');
}

function mahjongIdentity(string $id, string $name): array
{
    return ['guest_profile' => ['id' => $id, 'display_name' => $name], 'user' => null];
}

function createMahjongSchema(PDO $pdo): void
{
    $pdo->exec(<<<'SQL'
        CREATE TABLE mahjong_games (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            public_id TEXT NOT NULL UNIQUE,
            status TEXT NOT NULL DEFAULT 'waiting',
            state TEXT,
            state_version INTEGER NOT NULL DEFAULT 0,
            winner_seat TEXT,
            termination TEXT,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            started_at TEXT,
            finished_at TEXT
        );
        CREATE TABLE mahjong_game_players (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            game_id INTEGER NOT NULL,
            seat TEXT NOT NULL,
            user_id TEXT,
            guest_profile_id TEXT,
            display_name TEXT NOT NULL DEFAULT '',
            recovery_token_hash TEXT UNIQUE,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE (game_id, seat)
        );
        CREATE TABLE mahjong_game_links (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            game_id INTEGER NOT NULL,
            token_hash TEXT NOT NULL UNIQUE,
            purpose TEXT NOT NULL,
            created_by_player_id INTEGER,
            expires_at TEXT,
            revoked_at TEXT,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        );
        CREATE TABLE mahjong_game_moves (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            game_id INTEGER NOT NULL,
            move_number INTEGER NOT NULL,
            seat TEXT NOT NULL,
            action TEXT NOT NULL,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE (game_id, move_number)
        );
    SQL);
}

$pdo = new MahjongTestPdo();
createMahjongSchema($pdo);
$repository = new MahjongRepository($pdo, new LowestMahjongRandomSource());
$identities = [
    'east' => mahjongIdentity('00000000-0000-4000-8000-000000000001', 'East Player'),
    'south' => mahjongIdentity('00000000-0000-4000-8000-000000000002', 'South Player'),
    'west' => mahjongIdentity('00000000-0000-4000-8000-000000000003', 'West Player'),
    'north' => mahjongIdentity('00000000-0000-4000-8000-000000000004', 'North Player'),
    'fifth' => mahjongIdentity('00000000-0000-4000-8000-000000000005', 'Fifth Player'),
    'spectator' => mahjongIdentity('00000000-0000-4000-8000-000000000006', 'Spectator'),
    'recovered' => mahjongIdentity('00000000-0000-4000-8000-000000000007', 'Recovered East'),
];

$created = $repository->createGame([], $identities['east']);
$gameId = (string) $created['id'];
$invite = $created['invite_link'];
$eastRejoin = $created['rejoin_link'];
assertMahjongSame('waiting', $created['status'], 'new games wait for four players');
assertMahjongSame('east', $created['viewer']['seat'], 'creator occupies east');
assertMahjongSame(1, count($created['players']), 'only the creator is seated initially');
assertMahjongSame('play', $invite['type'], 'invite uses the play-link shape');
assertMahjongTrue(str_starts_with($invite['url'], '/mahjong/?join='), 'invite uses the Mahjong join URL');
assertMahjongTrue(str_starts_with($eastRejoin['url'], '/mahjong/game.php?id='), 'rejoin uses the Mahjong game URL');
assertMahjongSame(hash('sha256', $invite['token']), $pdo->query('SELECT token_hash FROM mahjong_game_links')->fetchColumn(), 'invite tokens are stored hashed');
assertMahjongSame(hash('sha256', $eastRejoin['token']), $pdo->query("SELECT recovery_token_hash FROM mahjong_game_players WHERE seat = 'east'")->fetchColumn(), 'rejoin tokens are stored hashed');

$rejoins = ['east' => $eastRejoin];
foreach (['south', 'west', 'north'] as $seat) {
    $claimed = $repository->claimLink($invite['token'], $identities[$seat]);
    assertMahjongSame($seat, $claimed['viewer']['seat'], "{$seat} receives the next seat");
    $rejoins[$seat] = $claimed['rejoin_link'];
}
assertMahjongSame('active', $claimed['status'], 'the fourth player activates and deals the game');
assertMahjongSame(1, $claimed['state_version'], 'dealing increments the state version');
assertMahjongSame(4, count($claimed['players']), 'all four seats are occupied');
assertMahjongSame('discard', $claimed['phase'], 'dealt games begin in the discard phase');
assertMahjongSame('east', $claimed['current_seat'], 'East begins the hand');

$repeat = $repository->claimLink($invite['token'], $identities['south']);
assertMahjongSame('south', $repeat['viewer']['seat'], 'a seated identity reclaims its own seat');
assertMahjongSame(4, (int) $pdo->query('SELECT count(*) FROM mahjong_game_players')->fetchColumn(), 'repeat claims do not create seats');
assertMahjongError(
    static fn () => $repository->claimLink($invite['token'], $identities['fifth']),
    409,
    'game_full',
    'a fifth identity cannot claim the reusable link',
);

foreach (['east', 'south', 'west', 'north'] as $seat) {
    $view = $repository->findGame($gameId, $identities[$seat]);
    assertMahjongSame($seat, $view['viewer']['seat'], "{$seat} reads its seat");
    assertMahjongSame($seat === 'east' ? 14 : 13, count($view['table']['hand']), "{$seat} sees only its concealed hand");
    assertMahjongTrue(!array_key_exists('wall', $view['table']), 'the wall order is never presented');
}
$spectator = $repository->findGame($gameId, $identities['spectator']);
assertMahjongSame([], $spectator['table']['hand'], 'spectators see no concealed hand');
assertMahjongSame([], $spectator['legal_actions'], 'spectators receive no legal actions');

$sparse = $repository->findGame($gameId, $identities['east'], 1);
foreach (['table', 'legal_actions', 'moves'] as $key) {
    assertMahjongSame(false, array_key_exists($key, $sparse), "matching since_version omits {$key}");
}

$list = $repository->listGamesForIdentity($identities['east'], 10, 0);
assertMahjongSame(1, count($list), 'players can list their games');
assertMahjongSame($gameId, $list[0]['id'], 'game list contains the active game');
assertMahjongSame(false, array_key_exists('table', $list[0]), 'game lists omit the position');

$eastView = $repository->findGame($gameId, $identities['east']);
assertMahjongError(
    static fn () => $repository->submitAction($gameId, ['type' => 'discard', 'tile_id' => 0], $identities['east']),
    409,
    'state_conflict',
    'expected_version is required',
);
assertMahjongError(
    static fn () => $repository->submitAction($gameId, [
        'type' => 'discard', 'tile_id' => 0, 'expected_version' => 0,
    ], $identities['east']),
    409,
    'state_conflict',
    'stale actions are rejected',
);
assertMahjongError(
    static fn () => $repository->submitAction($gameId, [
        'type' => 'discard', 'tile_id' => 0, 'expected_version' => 1,
    ], $identities['spectator']),
    403,
    'seat_required',
    'spectators cannot act',
);
assertMahjongError(
    static fn () => $repository->submitAction($gameId, [
        'type' => 'discard', 'tile_id' => 999, 'expected_version' => 1,
    ], $identities['east']),
    422,
    'illegal_discard',
    'rule errors retain their machine code',
);

$storedState = json_decode((string) $pdo->query('SELECT state FROM mahjong_games')->fetchColumn(), true, flags: JSON_THROW_ON_ERROR);
$domain = MahjongGame::fromState($storedState);
$discard = null;
$claimingSeat = null;
foreach ($domain->legalActions(Seat::East) as $candidate) {
    if (($candidate['type'] ?? null) !== 'discard') {
        continue;
    }
    $copy = MahjongGame::fromState($storedState);
    $copy->applyAction(Seat::East, $candidate);
    if ($copy->phase() !== 'claim') {
        continue;
    }
    foreach ([Seat::South, Seat::West, Seat::North] as $seat) {
        if (in_array(['type' => 'pass'], $copy->legalActions($seat), true)) {
            $discard = $candidate;
            $claimingSeat = $seat;
            break 2;
        }
    }
}
if ($discard === null || $claimingSeat === null) {
    throw new RuntimeException('The deterministic deal did not produce a claim-phase discard.');
}

$afterDiscard = $repository->submitAction($gameId, [
    ...$discard,
    'expected_version' => 1,
], $identities['east']);
assertMahjongSame(2, $afterDiscard['state_version'], 'a legal discard increments the version');
assertMahjongSame('claim', $afterDiscard['phase'], 'the selected discard opens a claim phase');
assertMahjongSame(1, count($afterDiscard['moves']), 'the discard is appended to move history');
assertMahjongSame('discard', $afterDiscard['moves'][0]['type'], 'move history stores the action');

$claimantName = $claimingSeat->value;
$afterPass = $repository->submitAction($gameId, [
    'type' => 'pass',
    'expected_version' => 2,
], $identities[$claimantName]);
assertMahjongSame(3, $afterPass['state_version'], 'a non-current claimant can pass');
assertMahjongSame(2, count($afterPass['moves']), 'claim responses are ordered in move history');
assertMahjongSame($claimantName, $afterPass['moves'][1]['seat'], 'history records the acting non-current seat');

$repository->updateGuestProfileSeatDisplayName(
    (string) $identities['east']['guest_profile']['id'],
    'Renamed East',
);
$renamed = $repository->findGame($gameId, $identities['east']);
assertMahjongSame('Renamed East', $renamed['players'][0]['display_name'], 'profile changes rename occupied seats');
assertMahjongSame(4, $renamed['state_version'], 'profile changes wake version-based polling');

$rejoined = $repository->rejoinSeat($eastRejoin['token'], $identities['recovered'], $gameId);
assertMahjongSame('east', $rejoined['viewer']['seat'], 'rejoin tokens rebind their seat to a new identity');
assertMahjongSame('Recovered East', $rejoined['players'][0]['display_name'], 'rejoin refreshes the seat display name');
assertMahjongSame(5, $rejoined['state_version'], 'rejoin increments the state version');
assertMahjongSame([], $repository->listGamesForIdentity($identities['east']), 'the old identity no longer owns the rebound seat');

$finished = $repository->submitAction($gameId, ['type' => 'resign'], $identities['south']);
assertMahjongSame('finished', $finished['status'], 'resignation finishes the game');
assertMahjongSame('resign', $finished['termination'], 'finished games persist the termination');
assertMahjongSame('west', $finished['winner_seat'], 'finished games persist the winner seat');
assertMahjongTrue($finished['finished_at'] !== null, 'finished games record a finish timestamp');
assertMahjongSame(3, (int) $pdo->query('SELECT count(*) FROM mahjong_game_moves')->fetchColumn(), 'every successful action has one move row');

// A concealed kong stays face-down in history as well as in the table view.
$concealedState = $storedState;
$eastTiles = &$concealedState['hands']['east']['tiles'];
$southTiles = &$concealedState['hands']['south']['tiles'];
$westTiles = &$concealedState['hands']['west']['tiles'];
$wallTiles = &$concealedState['wall'];
$swapTile = static function (array &$targetTiles, int $targetId, array &$sourceTiles, int $sourceId): void {
    $targetIndex = array_search($targetId, array_column($targetTiles, 'id'), true);
    $sourceIndex = array_search($sourceId, array_column($sourceTiles, 'id'), true);
    if (!is_int($targetIndex) || !is_int($sourceIndex)) {
        throw new RuntimeException('The deterministic concealed-kong fixture could not be assembled.');
    }
    [$targetTiles[$targetIndex], $sourceTiles[$sourceIndex]] = [$sourceTiles[$sourceIndex], $targetTiles[$targetIndex]];
};
$swapTile($eastTiles, 5, $southTiles, 2);
$swapTile($eastTiles, 9, $westTiles, 3);
$swapTile($eastTiles, 13, $wallTiles, 0);
unset($eastTiles, $southTiles, $westTiles, $wallTiles);
$restore = $pdo->prepare(<<<'SQL'
    UPDATE mahjong_games
    SET status = 'active', state = :state, state_version = 20,
        winner_seat = NULL, termination = NULL, finished_at = NULL
    WHERE public_id = :public_id
SQL);
$restore->execute(['state' => json_encode($concealedState, JSON_THROW_ON_ERROR), 'public_id' => $gameId]);
$pdo->exec('DELETE FROM mahjong_game_moves');
$concealedKong = $repository->submitAction($gameId, [
    'type' => 'declare_kong',
    'tile_id' => 1,
    'expected_version' => 20,
], $identities['recovered']);
assertMahjongTrue(array_key_exists('tile_id', $concealedKong['moves'][0]), 'concealed kong history keeps a face-down tile marker');
assertMahjongSame(null, $concealedKong['moves'][0]['tile_id'], 'concealed kong history hides its tile id');
$concealedSpectator = $repository->findGame($gameId, $identities['spectator']);
assertMahjongSame(null, $concealedSpectator['moves'][0]['tile_id'], 'spectators cannot infer a concealed kong from history');

fwrite(STDOUT, "mahjong multiplayer tests passed\n");
