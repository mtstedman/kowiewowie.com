#!/usr/bin/env php
<?php

declare(strict_types=1);

use Wowie\Api\Application;
use Wowie\Api\Config;
use Wowie\Api\Http\Request;
use Wowie\Api\Http\Response;

require_once __DIR__ . '/../api/bootstrap.php';

final class BlokusTestPdo extends PDO
{
    public function __construct()
    {
        parent::__construct('sqlite::memory:');
        $this->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->sqliteCreateFunction('now', static fn (): string => gmdate('Y-m-d\TH:i:sP'));
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $query = preg_replace('/\s+FOR UPDATE(?:\s+OF\s+[a-z_, ]+)?/i', '', $query) ?? $query;
        $query = preg_replace('/CAST\((:[a-z_]+) AS jsonb\)/i', 'CAST($1 AS text)', $query) ?? $query;
        $query = preg_replace("/now\(\) \+ interval '90 days'/i", "datetime(now(), '+90 days')", $query) ?? $query;

        return parent::prepare($query, $options);
    }
}

function assertBlokusSame(mixed $expected, mixed $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new RuntimeException($message . ': expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
}

function assertBlokusTrue(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

/** @param array<string, mixed> $body @param array<string, string> $query */
function blokusRequest(
    Application $application,
    string $cookie,
    string $method,
    string $path,
    array $body = [],
    array $query = [],
): Response {
    $_COOKIE['wowie_chess_guest'] = $cookie;

    return $application->handle(new Request(
        $method,
        $path,
        [],
        $query,
        in_array($method, ['POST', 'PATCH', 'PUT'], true)
            ? ($body === [] ? '{}' : json_encode($body, JSON_THROW_ON_ERROR))
            : ($body === [] ? '' : json_encode($body, JSON_THROW_ON_ERROR)),
        '127.0.0.1',
    ));
}

function blokusTokenFromUrl(string $url, string $name): string
{
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
    $token = $query[$name] ?? null;
    if (!is_string($token) || $token === '') {
        throw new RuntimeException("{$name} token is missing from {$url}");
    }

    return $token;
}

function createBlokusSchema(PDO $pdo): void
{
    $pdo->exec(<<<'SQL'
        CREATE TABLE chess_guest_profiles (
            id TEXT PRIMARY KEY,
            cookie_token_hash TEXT NOT NULL UNIQUE,
            display_name TEXT NOT NULL,
            last_seen_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            expires_at TEXT NOT NULL DEFAULT '2099-01-01T00:00:00+00:00',
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        );
        CREATE TABLE blokus_games (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            public_id TEXT NOT NULL UNIQUE,
            status TEXT NOT NULL DEFAULT 'waiting',
            state TEXT NOT NULL,
            state_version INTEGER NOT NULL DEFAULT 0,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            started_at TEXT,
            finished_at TEXT
        );
        CREATE TABLE blokus_game_players (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            game_id INTEGER NOT NULL,
            color TEXT NOT NULL,
            user_id TEXT,
            guest_profile_id TEXT,
            display_name TEXT NOT NULL,
            rejoin_token_hash TEXT UNIQUE,
            joined_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE (game_id, color),
            UNIQUE (game_id, user_id),
            UNIQUE (game_id, guest_profile_id)
        );
        CREATE TABLE blokus_game_links (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            game_id INTEGER NOT NULL,
            token_hash TEXT NOT NULL UNIQUE,
            purpose TEXT NOT NULL,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            expires_at TEXT,
            revoked_at TEXT
        );
        CREATE TABLE blokus_game_moves (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            game_id INTEGER NOT NULL,
            turn INTEGER NOT NULL,
            color TEXT NOT NULL,
            placement TEXT NOT NULL,
            state_before TEXT NOT NULL,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE (game_id, turn)
        );
    SQL);
}

$pdo = new BlokusTestPdo();
createBlokusSchema($pdo);
$identities = [
    'blue' => ['00000000-0000-4000-8000-000000000001', 'blue-cookie', 'Blue Player'],
    'yellow' => ['00000000-0000-4000-8000-000000000002', 'yellow-cookie', 'Yellow Player'],
    'red' => ['00000000-0000-4000-8000-000000000003', 'red-cookie', 'Red Player'],
    'green' => ['00000000-0000-4000-8000-000000000004', 'green-cookie', 'Green Player'],
    'spectator' => ['00000000-0000-4000-8000-000000000005', 'spectator-cookie', 'Spectator'],
    'fifth' => ['00000000-0000-4000-8000-000000000006', 'fifth-cookie', 'Fifth Player'],
    'recovered' => ['00000000-0000-4000-8000-000000000007', 'recovered-cookie', 'Recovered Blue'],
];
$insertProfile = $pdo->prepare(<<<'SQL'
    INSERT INTO chess_guest_profiles (id, cookie_token_hash, display_name, expires_at)
    VALUES (:id, :cookie_token_hash, :display_name, '2099-01-01T00:00:00+00:00')
SQL);
foreach ($identities as [$id, $cookie, $name]) {
    $insertProfile->execute(['id' => $id, 'cookie_token_hash' => hash('sha256', $cookie), 'display_name' => $name]);
}

$config = Config::load(dirname(__DIR__));
$application = new Application($config, $pdo);

$profile = blokusRequest($application, $identities['blue'][1], 'GET', '/v1/blokus/profile');
assertBlokusSame(200, $profile->status, 'profile endpoint responds');
assertBlokusSame('Blue Player', $profile->payload['data']['display_name'] ?? null, 'profile endpoint uses shared chess guest profile');

$created = blokusRequest($application, $identities['blue'][1], 'POST', '/v1/blokus/games');
assertBlokusSame(201, $created->status, 'game creation status');
$createdData = $created->payload['data'] ?? [];
$gameId = (string) ($createdData['game']['id'] ?? '');
$playToken = blokusTokenFromUrl((string) ($createdData['play_url'] ?? ''), 'invite');
$spectateToken = blokusTokenFromUrl((string) ($createdData['spectate_url'] ?? ''), 'spectate');
$blueRecovery = (string) ($createdData['rejoin_token'] ?? '');
assertBlokusSame('waiting', $createdData['game']['status'] ?? null, 'new game waits for four players');
assertBlokusSame('blue', $createdData['game']['viewer']['color'] ?? null, 'creator owns blue');
assertBlokusSame(21, count($createdData['game']['piece_catalog'] ?? []), 'full creation response includes catalog');
assertBlokusTrue($blueRecovery !== '', 'creator receives a private recovery credential');
assertBlokusSame(hash('sha256', $playToken), $pdo->query("SELECT token_hash FROM blokus_game_links WHERE purpose = 'play'")->fetchColumn(), 'play credential is stored hashed');
assertBlokusSame(false, str_contains((string) $pdo->query("SELECT token_hash FROM blokus_game_links WHERE purpose = 'play'")->fetchColumn(), $playToken), 'raw invite credential is not stored');

$waitingMove = blokusRequest($application, $identities['blue'][1], 'POST', "/v1/blokus/games/{$gameId}/moves", [
    'piece_id' => 'I1', 'rotation' => 0, 'reflected' => false, 'x' => 0, 'y' => 0, 'expected_version' => 0,
]);
assertBlokusSame(409, $waitingMove->status, 'waiting game refuses moves');
assertBlokusSame('game_not_active', $waitingMove->payload['error'] ?? null, 'waiting move error is stable');

$joinRecovery = [];
foreach (['yellow', 'red', 'green'] as $color) {
    $claimed = blokusRequest($application, $identities[$color][1], 'POST', '/v1/blokus/links/claim', ['token' => $playToken]);
    assertBlokusSame(200, $claimed->status, "{$color} claims reusable invitation");
    assertBlokusSame($color, $claimed->payload['data']['game']['viewer']['color'] ?? null, "{$color} receives the next color");
    $joinRecovery[$color] = (string) ($claimed->payload['data']['rejoin_token'] ?? '');
}
assertBlokusSame('active', $claimed->payload['data']['game']['status'] ?? null, 'fourth seat activates game');
assertBlokusSame(4, count($claimed->payload['data']['game']['players'] ?? []), 'exactly four colors are occupied');

$idempotent = blokusRequest($application, $identities['yellow'][1], 'POST', '/v1/blokus/links/claim', ['token' => $playToken]);
assertBlokusSame(200, $idempotent->status, 'repeat claim by seated identity is idempotent');
assertBlokusSame('yellow', $idempotent->payload['data']['game']['viewer']['color'] ?? null, 'repeat claim preserves seat');
assertBlokusSame(4, (int) $pdo->query('SELECT count(*) FROM blokus_game_players')->fetchColumn(), 'repeat claim creates no extra seat');
$joinRecovery['yellow'] = (string) $idempotent->payload['data']['rejoin_token'];

$full = blokusRequest($application, $identities['fifth'][1], 'POST', '/v1/blokus/links/claim', ['token' => $playToken]);
assertBlokusSame(409, $full->status, 'fifth identity is rejected');
assertBlokusSame('game_full', $full->payload['error'] ?? null, 'full-room error is stable');

foreach (['blue', 'yellow', 'red', 'green'] as $color) {
    $list = blokusRequest($application, $identities[$color][1], 'GET', '/v1/blokus/games');
    assertBlokusSame(200, $list->status, "{$color} can list games");
    $listed = $list->payload['data']['games'][0] ?? [];
    assertBlokusSame($gameId, $listed['id'] ?? null, "{$color} list contains game");
    assertBlokusSame(false, array_key_exists('state', $listed), 'game lists omit state');
    assertBlokusSame(false, array_key_exists('piece_catalog', $listed), 'game lists omit catalog');

    $view = blokusRequest($application, $identities[$color][1], 'GET', "/v1/blokus/games/{$gameId}");
    assertBlokusSame($color, $view->payload['data']['viewer']['color'] ?? null, "{$color} reads its seat");
    assertBlokusSame(false, $view->payload['data']['viewer']['spectator'] ?? null, 'seated viewer is not a spectator');
}

$unauthorizedRead = blokusRequest($application, $identities['spectator'][1], 'GET', "/v1/blokus/games/{$gameId}");
assertBlokusSame(403, $unauthorizedRead->status, 'uncredentialed spectator cannot read game');
$spectatorView = blokusRequest($application, $identities['spectator'][1], 'GET', "/v1/blokus/games/{$gameId}", [], ['token' => $spectateToken]);
assertBlokusSame(200, $spectatorView->status, 'spectator credential grants read-only view');
assertBlokusSame(true, $spectatorView->payload['data']['viewer']['spectator'] ?? null, 'spectator view is identified');
assertBlokusSame(null, $spectatorView->payload['data']['viewer']['color'], 'spectator owns no color');
$currentVersion = (int) ($spectatorView->payload['data']['state_version'] ?? -1);
$sparse = blokusRequest($application, $identities['blue'][1], 'GET', "/v1/blokus/games/{$gameId}", [], ['since_version' => (string) $currentVersion]);
assertBlokusSame(false, array_key_exists('state', $sparse->payload['data'] ?? []), 'matching sparse poll omits state');
assertBlokusSame(false, array_key_exists('piece_catalog', $sparse->payload['data'] ?? []), 'matching sparse poll omits catalog');
assertBlokusSame(4, count($sparse->payload['data']['players'] ?? []), 'sparse poll retains metadata');

$spectatorMove = blokusRequest($application, $identities['spectator'][1], 'POST', "/v1/blokus/games/{$gameId}/moves", [
    'piece_id' => 'I1', 'rotation' => 0, 'reflected' => false, 'x' => 0, 'y' => 0, 'expected_version' => $currentVersion,
]);
assertBlokusSame(403, $spectatorMove->status, 'spectator cannot mutate');
assertBlokusSame('seat_required', $spectatorMove->payload['error'] ?? null, 'spectator move error is stable');

$outOfTurn = blokusRequest($application, $identities['yellow'][1], 'POST', "/v1/blokus/games/{$gameId}/moves", [
    'piece_id' => 'I1', 'rotation' => 0, 'reflected' => false, 'x' => 19, 'y' => 0, 'expected_version' => $currentVersion,
]);
assertBlokusSame(409, $outOfTurn->status, 'out-of-turn move is rejected');
assertBlokusSame('not_your_turn', $outOfTurn->payload['error'] ?? null, 'out-of-turn error is stable');

$stale = blokusRequest($application, $identities['blue'][1], 'POST', "/v1/blokus/games/{$gameId}/moves", [
    'piece_id' => 'unknown', 'rotation' => 0, 'reflected' => false, 'x' => 0, 'y' => 0, 'expected_version' => $currentVersion + 1,
]);
assertBlokusSame(409, $stale->status, 'stale version is checked before semantic placement');
assertBlokusSame('state_conflict', $stale->payload['error'] ?? null, 'stale error is stable');

$illegal = blokusRequest($application, $identities['blue'][1], 'POST', "/v1/blokus/games/{$gameId}/moves", [
    'piece_id' => 'I1', 'rotation' => 0, 'reflected' => false, 'x' => 1, 'y' => 1, 'expected_version' => $currentVersion,
]);
assertBlokusSame(422, $illegal->status, 'illegal placement is rejected');
assertBlokusSame('illegal_move', $illegal->payload['error'] ?? null, 'illegal placement error is stable');
assertBlokusSame($currentVersion, (int) $pdo->query("SELECT state_version FROM blokus_games WHERE public_id = '{$gameId}'")->fetchColumn(), 'rejected moves do not alter game');

$afterBlue = blokusRequest($application, $identities['blue'][1], 'POST', "/v1/blokus/games/{$gameId}/moves", [
    'piece_id' => 'I1', 'rotation' => 0, 'reflected' => false, 'x' => 0, 'y' => 0, 'expected_version' => $currentVersion,
]);
assertBlokusSame(200, $afterBlue->status, 'authoritative first move succeeds');
assertBlokusSame($currentVersion + 1, $afterBlue->payload['data']['state_version'] ?? null, 'move increments state version');
assertBlokusSame('yellow', $afterBlue->payload['data']['state']['current_color'] ?? null, 'domain advances turn');
assertBlokusSame('blue', $afterBlue->payload['data']['state']['board'][0][0] ?? null, 'domain placement is persisted');
foreach (['blue', 'yellow', 'red', 'green'] as $color) {
    $view = blokusRequest($application, $identities[$color][1], 'GET', "/v1/blokus/games/{$gameId}");
    assertBlokusSame($currentVersion + 1, $view->payload['data']['state_version'] ?? null, "{$color} reads the persisted move");
}
$spectatorAfter = blokusRequest($application, $identities['spectator'][1], 'GET', "/v1/blokus/games/{$gameId}", [], ['token' => $spectateToken]);
assertBlokusSame('blue', $spectatorAfter->payload['data']['state']['board'][0][0] ?? null, 'spectator reads persisted move');

$rejoined = blokusRequest($application, $identities['recovered'][1], 'POST', '/v1/blokus/rejoin', ['token' => $blueRecovery]);
assertBlokusSame(200, $rejoined->status, 'private recovery credential restores seat');
assertBlokusSame('blue', $rejoined->payload['data']['game']['viewer']['color'] ?? null, 'recovered identity owns blue');
$rotatedRecovery = (string) ($rejoined->payload['data']['rejoin_token'] ?? '');
assertBlokusTrue($rotatedRecovery !== '' && $rotatedRecovery !== $blueRecovery, 'recovery credential rotates');
assertBlokusSame(404, blokusRequest($application, $identities['blue'][1], 'POST', '/v1/blokus/rejoin', ['token' => $blueRecovery])->status, 'old recovery credential is invalid');
assertBlokusSame(403, blokusRequest($application, $identities['blue'][1], 'GET', "/v1/blokus/games/{$gameId}")->status, 'former identity loses seat ownership');
assertBlokusSame('blue', blokusRequest($application, $identities['recovered'][1], 'GET', "/v1/blokus/games/{$gameId}")->payload['data']['viewer']['color'] ?? null, 'new identity retains recovered ownership');

$renamed = blokusRequest($application, $identities['yellow'][1], 'PATCH', '/v1/blokus/profile', ['display_name' => 'Yellow Renamed']);
assertBlokusSame(200, $renamed->status, 'profile update succeeds');
assertBlokusSame('Yellow Renamed', $renamed->payload['data']['display_name'] ?? null, 'profile update returns new name');
$renamedView = blokusRequest($application, $identities['red'][1], 'GET', "/v1/blokus/games/{$gameId}");
assertBlokusSame('Yellow Renamed', $renamedView->payload['data']['players'][1]['display_name'] ?? null, 'profile update propagates to game seats');

$nearFinal = $afterBlue->payload['data']['state'];
$nearFinal['remaining'] = ['blue' => ['I1'], 'yellow' => [], 'red' => [], 'green' => []];
$nearFinal['current_color'] = 'blue';
$nearFinal['turn'] = 83;
$nearFinal['blocked'] = ['yellow', 'red', 'green'];
$nearFinal['last_piece'] = ['blue' => null, 'yellow' => null, 'red' => null, 'green' => null];
$nearFinal['scores'] = ['blue' => -1, 'yellow' => 15, 'red' => 15, 'green' => 15];
$nearFinal['winners'] = [];
$nearFinal['termination'] = null;
$seedFinal = $pdo->prepare('UPDATE blokus_games SET state = :state, state_version = 7, status = \'active\' WHERE public_id = :public_id');
$seedFinal->execute(['state' => json_encode($nearFinal, JSON_THROW_ON_ERROR), 'public_id' => $gameId]);
$finished = blokusRequest($application, $identities['recovered'][1], 'POST', "/v1/blokus/games/{$gameId}/moves", [
    'piece_id' => 'I1', 'rotation' => 0, 'reflected' => false, 'x' => 1, 'y' => 1, 'expected_version' => 7,
]);
assertBlokusSame(200, $finished->status, 'final legal move succeeds');
assertBlokusSame('finished', $finished->payload['data']['status'] ?? null, 'no legal moves finishes game');
assertBlokusSame('no_legal_moves', $finished->payload['data']['state']['termination'] ?? null, 'termination is persisted');
assertBlokusSame(['blue' => 20, 'yellow' => 15, 'red' => 15, 'green' => 15], $finished->payload['data']['state']['scores'] ?? null, 'final scores are authoritative');
assertBlokusSame(['blue'], $finished->payload['data']['state']['winners'] ?? null, 'winner is persisted');
$storedState = json_decode((string) $pdo->query("SELECT state FROM blokus_games WHERE public_id = '{$gameId}'")->fetchColumn(), true, flags: JSON_THROW_ON_ERROR);
assertBlokusSame(20, $storedState['scores']['blue'] ?? null, 'final score persists in storage');
assertBlokusSame(2, (int) $pdo->query('SELECT count(*) FROM blokus_game_moves')->fetchColumn(), 'move history persists both accepted moves');

$linkId = (int) $pdo->query("SELECT id FROM blokus_game_links WHERE purpose = 'spectate' ORDER BY id LIMIT 1")->fetchColumn();
$pdo->exec("UPDATE blokus_game_links SET revoked_at = now() WHERE id = {$linkId}");
$revokedRead = blokusRequest($application, $identities['spectator'][1], 'GET', "/v1/blokus/games/{$gameId}", [], ['token' => $spectateToken]);
assertBlokusSame(409, $revokedRead->status, 'revoked spectator credential is refused');
assertBlokusSame('link_revoked', $revokedRead->payload['error'] ?? null, 'revocation error is stable');

unset($_COOKIE['wowie_chess_guest']);
fwrite(STDOUT, "Blokus multiplayer API regressions passed.\n");
