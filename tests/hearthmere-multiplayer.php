#!/usr/bin/env php
<?php

declare(strict_types=1);

use Wowie\Api\Application;
use Wowie\Api\Config;
use Wowie\Api\Http\Request;
use Wowie\Api\Http\Response;

require_once __DIR__ . '/../api/bootstrap.php';

final class HearthmereTestPdo extends PDO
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

function assertHearthmereSame(mixed $expected, mixed $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new RuntimeException($message . ': expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
}

function assertHearthmereTrue(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

/** @param array<string, mixed> $body @param array<string, string> $query */
function hearthmereRequest(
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
            : '',
        '127.0.0.1',
    ));
}

function hearthmereToken(string $url): string
{
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
    $token = $query['invite'] ?? null;
    if (!is_string($token) || $token === '') {
        throw new RuntimeException("invite token is missing from {$url}");
    }

    return $token;
}

function createHearthmereSchema(PDO $pdo): void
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
        CREATE TABLE hearthmere_games (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            public_id TEXT NOT NULL UNIQUE,
            status TEXT NOT NULL DEFAULT 'waiting',
            max_players INTEGER NOT NULL,
            state TEXT,
            state_version INTEGER NOT NULL DEFAULT 0,
            host_player_id INTEGER,
            started_at TEXT,
            finished_at TEXT,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        );
        CREATE TABLE hearthmere_game_players (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            game_id INTEGER NOT NULL,
            seat_number INTEGER NOT NULL,
            user_id TEXT,
            guest_profile_id TEXT,
            display_name TEXT NOT NULL,
            rejoin_token_hash TEXT UNIQUE,
            joined_at TEXT,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE (game_id, seat_number),
            UNIQUE (game_id, user_id),
            UNIQUE (game_id, guest_profile_id)
        );
        CREATE TABLE hearthmere_game_links (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            game_id INTEGER NOT NULL,
            token_hash TEXT NOT NULL UNIQUE,
            expires_at TEXT,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        );
    SQL);
}

/** @param array<string, mixed> $state */
function seedHearthmereState(PDO $pdo, string $gameId, array $state, int $version): void
{
    $statement = $pdo->prepare(<<<'SQL'
        UPDATE hearthmere_games
        SET state = :state, status = 'active', state_version = :version, finished_at = NULL
        WHERE public_id = :public_id
    SQL);
    $statement->execute([
        'state' => json_encode($state, JSON_THROW_ON_ERROR),
        'version' => $version,
        'public_id' => $gameId,
    ]);
}

$pdo = new HearthmereTestPdo();
createHearthmereSchema($pdo);
$names = ['Host', 'Birch', 'Peat', 'Salt', 'Barley', 'Copper', 'Spectator', 'Recovered'];
$profiles = [];
$insertProfile = $pdo->prepare(<<<'SQL'
    INSERT INTO chess_guest_profiles (id, cookie_token_hash, display_name, expires_at)
    VALUES (:id, :cookie_token_hash, :display_name, '2099-01-01T00:00:00+00:00')
SQL);
foreach ($names as $index => $name) {
    $cookie = strtolower($name) . '-hearthmere-cookie';
    $id = sprintf('10000000-0000-4000-8000-%012d', $index + 1);
    $profiles[strtolower($name)] = ['id' => $id, 'cookie' => $cookie, 'name' => $name . ' Player'];
    $insertProfile->execute([
        'id' => $id,
        'cookie_token_hash' => hash('sha256', $cookie),
        'display_name' => $name . ' Player',
    ]);
}

$application = new Application(Config::load(dirname(__DIR__)), $pdo);
$root = hearthmereRequest($application, $profiles['spectator']['cookie'], 'GET', '/');
assertHearthmereTrue(in_array('/v1/hearthmere/games', $root->payload['resources'] ?? [], true), 'root advertises Hearthmere games');

$profile = hearthmereRequest($application, $profiles['host']['cookie'], 'GET', '/v1/hearthmere/profile');
assertHearthmereSame(['display_name' => 'Host Player'], $profile->payload['data'] ?? null, 'profile response is minimal');
assertHearthmereSame(422, hearthmereRequest($application, $profiles['host']['cookie'], 'POST', '/v1/hearthmere/games', ['max_players' => 5])->status, 'capacity is validated');

$created = hearthmereRequest($application, $profiles['host']['cookie'], 'POST', '/v1/hearthmere/games', ['max_players' => 3]);
assertHearthmereSame(201, $created->status, 'game creation succeeds');
$bundle = $created->payload['data'] ?? [];
$gameId = (string) ($bundle['game']['id'] ?? '');
$invite = hearthmereToken((string) ($bundle['play_url'] ?? ''));
$hostRecovery = (string) ($bundle['rejoin_token'] ?? '');
assertHearthmereSame('waiting', $bundle['game']['status'] ?? null, 'new game waits');
assertHearthmereSame(0, $bundle['game']['version'] ?? null, 'new game starts at version zero');
assertHearthmereSame(0, $bundle['game']['host_seat'] ?? null, 'creator is host seat zero');
assertHearthmereSame(0, $bundle['game']['viewer_seat'] ?? null, 'creator owns seat zero');
assertHearthmereSame(null, $bundle['game']['view'] ?? 'missing', 'waiting view is null');
assertHearthmereSame(hash('sha256', $invite), $pdo->query('SELECT token_hash FROM hearthmere_game_links ORDER BY id LIMIT 1')->fetchColumn(), 'invite is stored hash-only');
assertHearthmereSame(hash('sha256', $hostRecovery), $pdo->query('SELECT rejoin_token_hash FROM hearthmere_game_players ORDER BY id LIMIT 1')->fetchColumn(), 'recovery is stored hash-only');

$list = hearthmereRequest($application, $profiles['host']['cookie'], 'GET', '/v1/hearthmere/games');
assertHearthmereSame($gameId, $list->payload['data'][0]['id'] ?? null, 'identity lists its game');
assertHearthmereSame(false, array_key_exists('view', $list->payload['data'][0] ?? []), 'game list is summary-only');

$duplicate = hearthmereRequest($application, $profiles['host']['cookie'], 'POST', '/v1/hearthmere/links/claim', ['token' => $invite]);
assertHearthmereSame(409, $duplicate->status, 'one identity cannot claim twice');
assertHearthmereSame(0, (int) $pdo->query("SELECT state_version FROM hearthmere_games WHERE public_id = '{$gameId}'")->fetchColumn(), 'rejected claim does not mutate');

$birch = hearthmereRequest($application, $profiles['birch']['cookie'], 'POST', '/v1/hearthmere/links/claim', ['token' => $invite]);
assertHearthmereSame(1, $birch->payload['data']['game']['version'] ?? null, 'first join bumps version');
$birchRecovery = (string) ($birch->payload['data']['rejoin_token'] ?? '');
$peat = hearthmereRequest($application, $profiles['peat']['cookie'], 'POST', '/v1/hearthmere/links/claim', ['token' => $invite]);
assertHearthmereSame(2, $peat->payload['data']['game']['version'] ?? null, 'second join bumps version');
assertHearthmereSame(409, hearthmereRequest($application, $profiles['salt']['cookie'], 'POST', '/v1/hearthmere/links/claim', ['token' => $invite])->status, 'full game rejects claims');

$nonHostLink = hearthmereRequest($application, $profiles['birch']['cookie'], 'POST', "/v1/hearthmere/games/{$gameId}/links");
assertHearthmereSame(403, $nonHostLink->status, 'non-host cannot create links');
$nonHostStart = hearthmereRequest($application, $profiles['birch']['cookie'], 'POST', "/v1/hearthmere/games/{$gameId}/actions", [
    'type' => 'start', 'expected_version' => 2,
]);
assertHearthmereSame(403, $nonHostStart->status, 'non-host cannot start');

$started = hearthmereRequest($application, $profiles['host']['cookie'], 'POST', "/v1/hearthmere/games/{$gameId}/actions", [
    'type' => 'start', 'expected_version' => 2,
]);
assertHearthmereSame(200, $started->status, 'host starts game');
assertHearthmereSame('active', $started->payload['data']['status'] ?? null, 'start persists active status');
assertHearthmereSame(3, $started->payload['data']['version'] ?? null, 'start increments once');
assertHearthmereSame(['id', 'status', 'version', 'max_players', 'host_seat', 'viewer_seat', 'seats', 'view'], array_keys($started->payload['data'] ?? []), 'game shape matches contract');

$hostView = hearthmereRequest($application, $profiles['host']['cookie'], 'GET', "/v1/hearthmere/games/{$gameId}");
$birchView = hearthmereRequest($application, $profiles['birch']['cookie'], 'GET', "/v1/hearthmere/games/{$gameId}");
$spectatorView = hearthmereRequest($application, $profiles['spectator']['cookie'], 'GET', "/v1/hearthmere/games/{$gameId}");
assertHearthmereSame(0, $hostView->payload['data']['view']['self']['seat'] ?? null, 'host receives seat-zero private view');
assertHearthmereSame(1, $birchView->payload['data']['view']['self']['seat'] ?? null, 'second player receives only its private view');
assertHearthmereSame(null, $spectatorView->payload['data']['viewer_seat'] ?? 'missing', 'spectator owns no seat');
assertHearthmereSame(null, $spectatorView->payload['data']['view']['self'] ?? 'missing', 'spectator receives no private state');
assertHearthmereSame(null, $spectatorView->payload['data']['view']['options'] ?? 'missing', 'spectator receives no action options');
$spectatorJson = json_encode($spectatorView->payload, JSON_THROW_ON_ERROR);
assertHearthmereSame(false, str_contains($spectatorJson, 'seat_count'), 'raw state is never returned');
assertHearthmereSame(false, str_contains($spectatorJson, 'pending_discards'), 'raw pending state is never returned');

$unchanged = hearthmereRequest($application, $profiles['spectator']['cookie'], 'GET', "/v1/hearthmere/games/{$gameId}", [], ['since_version' => '3']);
assertHearthmereSame(true, $unchanged->payload['data']['unchanged'] ?? false, 'matching version marks response unchanged');
assertHearthmereSame(false, array_key_exists('view', $unchanged->payload['data'] ?? []), 'unchanged response omits view');

$stale = hearthmereRequest($application, $profiles['host']['cookie'], 'POST', "/v1/hearthmere/games/{$gameId}/actions", [
    'type' => 'setup_place', 'expected_version' => 2, 'vertex' => -1, 'edge' => -1,
]);
assertHearthmereSame(409, $stale->status, 'stale version wins before action validation');
assertHearthmereSame('state_conflict', $stale->payload['error'] ?? null, 'stale version uses stable conflict code');
assertHearthmereSame(3, (int) $pdo->query("SELECT state_version FROM hearthmere_games WHERE public_id = '{$gameId}'")->fetchColumn(), 'stale action does not mutate');
assertHearthmereSame(403, hearthmereRequest($application, $profiles['spectator']['cookie'], 'POST', "/v1/hearthmere/games/{$gameId}/actions", ['type' => 'roll', 'expected_version' => 3])->status, 'spectator cannot act');
assertHearthmereSame(422, hearthmereRequest($application, $profiles['host']['cookie'], 'POST', "/v1/hearthmere/games/{$gameId}/actions", ['type' => 'roll'])->status, 'action requires expected version');
assertHearthmereSame(405, hearthmereRequest($application, $profiles['host']['cookie'], 'GET', "/v1/hearthmere/games/{$gameId}/actions")->status, 'unsupported action method is rejected');

$setup = $hostView->payload['data']['view']['options']['setup'][0] ?? null;
assertHearthmereTrue(is_array($setup) && isset($setup['vertex'], $setup['edges'][0]), 'host has a setup placement');
$placed = hearthmereRequest($application, $profiles['host']['cookie'], 'POST', "/v1/hearthmere/games/{$gameId}/actions", [
    'type' => 'setup_place',
    'expected_version' => 3,
    'vertex' => $setup['vertex'],
    'edge' => $setup['edges'][0],
]);
assertHearthmereSame(4, $placed->payload['data']['version'] ?? null, 'domain action persists once');
$wrongTurn = hearthmereRequest($application, $profiles['host']['cookie'], 'POST', "/v1/hearthmere/games/{$gameId}/actions", [
    'type' => 'setup_place', 'expected_version' => 4, 'vertex' => $setup['vertex'], 'edge' => $setup['edges'][0],
]);
assertHearthmereSame(409, $wrongTurn->status, 'wrong-turn action is rejected');
assertHearthmereSame('not_your_turn', $wrongTurn->payload['error'] ?? null, 'wrong-turn code is mapped');

$state = json_decode((string) $pdo->query("SELECT state FROM hearthmere_games WHERE public_id = '{$gameId}'")->fetchColumn(), true, flags: JSON_THROW_ON_ERROR);
$emptyGoods = ['birch' => 0, 'peat' => 0, 'salt' => 0, 'barley' => 0, 'copper' => 0];
$state['phase'] = 'discard';
$state['turn_seat'] = 0;
$state['pending_discards'] = [0 => 1, 1 => 1];
$state['players'][0]['goods'] = [...$emptyGoods, 'birch' => 1];
$state['players'][1]['goods'] = [...$emptyGoods, 'peat' => 1];
seedHearthmereState($pdo, $gameId, $state, 20);
$discardOne = hearthmereRequest($application, $profiles['host']['cookie'], 'POST', "/v1/hearthmere/games/{$gameId}/actions", [
    'type' => 'discard', 'expected_version' => 20, 'goods' => [...$emptyGoods, 'birch' => 1],
]);
assertHearthmereSame(21, $discardOne->payload['data']['version'] ?? null, 'first pending discard succeeds');
assertHearthmereSame(409, hearthmereRequest($application, $profiles['birch']['cookie'], 'POST', "/v1/hearthmere/games/{$gameId}/actions", [
    'type' => 'discard', 'expected_version' => 20, 'goods' => [...$emptyGoods, 'peat' => 1],
])->status, 'second pending discard refetches after conflict');
$discardTwo = hearthmereRequest($application, $profiles['birch']['cookie'], 'POST', "/v1/hearthmere/games/{$gameId}/actions", [
    'type' => 'discard', 'expected_version' => 21, 'goods' => [...$emptyGoods, 'peat' => 1],
]);
assertHearthmereSame(22, $discardTwo->payload['data']['version'] ?? null, 'second pending discard succeeds after refetch');

$tradeState = json_decode((string) $pdo->query("SELECT state FROM hearthmere_games WHERE public_id = '{$gameId}'")->fetchColumn(), true, flags: JSON_THROW_ON_ERROR);
$tradeState['phase'] = 'main';
$tradeState['turn_seat'] = 0;
$tradeState['pending_discards'] = [];
$tradeState['trade'] = [
    'seat' => 0,
    'give' => ['birch' => 1, 'peat' => 0, 'salt' => 0, 'barley' => 0, 'copper' => 0],
    'want' => ['birch' => 0, 'peat' => 1, 'salt' => 0, 'barley' => 0, 'copper' => 0],
    'responses' => [1 => 'waiting', 2 => 'waiting'],
];
seedHearthmereState($pdo, $gameId, $tradeState, 30);
$tradeOne = hearthmereRequest($application, $profiles['birch']['cookie'], 'POST', "/v1/hearthmere/games/{$gameId}/actions", [
    'type' => 'respond_trade', 'expected_version' => 30, 'accept' => false,
]);
assertHearthmereSame(31, $tradeOne->payload['data']['version'] ?? null, 'first trade response succeeds');
assertHearthmereSame(409, hearthmereRequest($application, $profiles['peat']['cookie'], 'POST', "/v1/hearthmere/games/{$gameId}/actions", [
    'type' => 'respond_trade', 'expected_version' => 30, 'accept' => false,
])->status, 'second trade response refetches after conflict');
$tradeTwo = hearthmereRequest($application, $profiles['peat']['cookie'], 'POST', "/v1/hearthmere/games/{$gameId}/actions", [
    'type' => 'respond_trade', 'expected_version' => 31, 'accept' => false,
]);
assertHearthmereSame(32, $tradeTwo->payload['data']['version'] ?? null, 'second trade response succeeds after refetch');

$linkCountBeforeRejoin = (int) $pdo->query('SELECT count(*) FROM hearthmere_game_links')->fetchColumn();
$rejoined = hearthmereRequest($application, $profiles['recovered']['cookie'], 'POST', '/v1/hearthmere/rejoin', [
    'token' => $hostRecovery, 'game_id' => $gameId,
]);
assertHearthmereSame(200, $rejoined->status, 'seat recovery succeeds');
assertHearthmereSame(['game', 'rejoin_token'], array_keys($rejoined->payload['data'] ?? []), 'recovery returns only the contracted fields');
assertHearthmereSame($linkCountBeforeRejoin, (int) $pdo->query('SELECT count(*) FROM hearthmere_game_links')->fetchColumn(), 'recovery does not mint an invitation');
assertHearthmereSame(0, $rejoined->payload['data']['game']['viewer_seat'] ?? null, 'recovery moves host seat to caller');
$rotatedRecovery = (string) ($rejoined->payload['data']['rejoin_token'] ?? '');
assertHearthmereTrue($rotatedRecovery !== '' && $rotatedRecovery !== $hostRecovery, 'recovery rotates token');
assertHearthmereSame(404, hearthmereRequest($application, $profiles['host']['cookie'], 'POST', '/v1/hearthmere/rejoin', ['token' => $hostRecovery])->status, 'reused recovery token is rejected');
assertHearthmereSame(404, hearthmereRequest($application, $profiles['host']['cookie'], 'POST', '/v1/hearthmere/rejoin', ['token' => str_repeat('a', 43)])->status, 'unknown recovery token is rejected');
assertHearthmereSame(hash('sha256', $rotatedRecovery), $pdo->query("SELECT rejoin_token_hash FROM hearthmere_game_players WHERE game_id = (SELECT id FROM hearthmere_games WHERE public_id = '{$gameId}') AND seat_number = 0")->fetchColumn(), 'rotated recovery remains hash-only');

$renamed = hearthmereRequest($application, $profiles['birch']['cookie'], 'PATCH', '/v1/hearthmere/profile', ['display_name' => 'Birch Renamed']);
assertHearthmereSame(['display_name' => 'Birch Renamed'], $renamed->payload['data'] ?? null, 'profile update response is minimal');
$renamedGame = hearthmereRequest($application, $profiles['spectator']['cookie'], 'GET', "/v1/hearthmere/games/{$gameId}");
assertHearthmereSame('Birch Renamed', $renamedGame->payload['data']['seats'][1]['display_name'] ?? null, 'profile update propagates to seats');

$gapCreated = hearthmereRequest($application, $profiles['host']['cookie'], 'POST', '/v1/hearthmere/games', ['max_players' => 4]);
$gapId = (string) ($gapCreated->payload['data']['game']['id'] ?? '');
$gapInvite = hearthmereToken((string) ($gapCreated->payload['data']['play_url'] ?? ''));
hearthmereRequest($application, $profiles['barley']['cookie'], 'POST', '/v1/hearthmere/links/claim', ['token' => $gapInvite]);
$gapThird = hearthmereRequest($application, $profiles['copper']['cookie'], 'POST', '/v1/hearthmere/links/claim', ['token' => $gapInvite]);
assertHearthmereSame(2, $gapThird->payload['data']['game']['viewer_seat'] ?? null, 'third player initially occupies seat two');
$gapLeave = hearthmereRequest($application, $profiles['barley']['cookie'], 'POST', "/v1/hearthmere/games/{$gapId}/actions", ['type' => 'leave', 'expected_version' => 2]);
assertHearthmereSame([0, 2], array_column($gapLeave->payload['data']['seats'] ?? [], 'seat'), 'waiting leave frees its seat');
$gapStarted = hearthmereRequest($application, $profiles['host']['cookie'], 'POST', "/v1/hearthmere/games/{$gapId}/actions", ['type' => 'start', 'expected_version' => 3]);
assertHearthmereSame([0, 1], array_column($gapStarted->payload['data']['seats'] ?? [], 'seat'), 'host start closes seat gaps');
assertHearthmereSame(2, count($gapStarted->payload['data']['view']['players'] ?? []), 'domain starts with compact seat count');
assertHearthmereSame(409, hearthmereRequest($application, $profiles['salt']['cookie'], 'POST', '/v1/hearthmere/links/claim', ['token' => $gapInvite])->status, 'active game rejects further claims');

$waiting = hearthmereRequest($application, $profiles['salt']['cookie'], 'POST', '/v1/hearthmere/games', ['max_players' => 3]);
$waitingId = (string) ($waiting->payload['data']['game']['id'] ?? '');
$waitingInvite = hearthmereToken((string) ($waiting->payload['data']['play_url'] ?? ''));
$waitingLink = hearthmereRequest($application, $profiles['salt']['cookie'], 'POST', "/v1/hearthmere/games/{$waitingId}/links", ['expires_in_seconds' => 1]);
assertHearthmereSame(201, $waitingLink->status, 'host creates invitation');
$expiredToken = hearthmereToken((string) ($waitingLink->payload['data']['play_url'] ?? ''));
$pdo->prepare('UPDATE hearthmere_game_links SET expires_at = :expires_at WHERE token_hash = :token_hash')->execute([
    'expires_at' => '2000-01-01T00:00:00+00:00',
    'token_hash' => hash('sha256', $expiredToken),
]);
assertHearthmereSame(410, hearthmereRequest($application, $profiles['barley']['cookie'], 'POST', '/v1/hearthmere/links/claim', ['token' => $expiredToken])->status, 'expired invitation is rejected');
assertHearthmereSame(0, (int) $pdo->query("SELECT state_version FROM hearthmere_games WHERE public_id = '{$waitingId}'")->fetchColumn(), 'expired invitation does not mutate');
$waitingJoined = hearthmereRequest($application, $profiles['barley']['cookie'], 'POST', '/v1/hearthmere/links/claim', ['token' => $waitingInvite]);
assertHearthmereSame(1, $waitingJoined->payload['data']['game']['version'] ?? null, 'waiting companion joins');
$hostLeft = hearthmereRequest($application, $profiles['salt']['cookie'], 'POST', "/v1/hearthmere/games/{$waitingId}/actions", ['type' => 'leave', 'expected_version' => 1]);
assertHearthmereSame('abandoned', $hostLeft->payload['data']['status'] ?? null, 'host leaving waiting game abandons it');
assertHearthmereSame(null, $hostLeft->payload['data']['host_seat'] ?? 'missing', 'abandoned game has no host');
assertHearthmereSame([1], array_column($hostLeft->payload['data']['seats'] ?? [], 'seat'), 'other waiting seats remain after host abandons');
assertHearthmereSame(409, hearthmereRequest($application, $profiles['copper']['cookie'], 'POST', '/v1/hearthmere/links/claim', ['token' => $waitingInvite])->status, 'abandoned game rejects claims');

$mismatch = hearthmereRequest($application, $profiles['spectator']['cookie'], 'POST', '/v1/hearthmere/rejoin', [
    'token' => $birchRecovery, 'game_id' => $gapId,
]);
assertHearthmereSame(409, $mismatch->status, 'recovery token is bound to its game');
assertHearthmereSame(405, hearthmereRequest($application, $profiles['host']['cookie'], 'PUT', '/v1/hearthmere/profile')->status, 'unsupported profile method is rejected');
assertHearthmereSame(422, hearthmereRequest($application, $profiles['host']['cookie'], 'POST', '/v1/hearthmere/links/claim', ['token' => ''])->status, 'empty invitation token is malformed');

unset($_COOKIE['wowie_chess_guest']);
fwrite(STDOUT, "Hearthmere multiplayer repository/API regressions passed.\n");
