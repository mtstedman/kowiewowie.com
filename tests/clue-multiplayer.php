#!/usr/bin/env php
<?php

declare(strict_types=1);

use Wowie\Api\Application;
use Wowie\Api\Config;
use Wowie\Api\Http\Request;
use Wowie\Api\Http\Response;
use Wowie\Api\Clue\ClueGame;
use Wowie\Api\Clue\Mansion;
use Wowie\Api\Clue\SecureRandomizer;
use Wowie\Api\Clue\Suspect;
use Wowie\Api\Clue\Weapon;
use Wowie\Api\Clue\Room;

require_once __DIR__ . '/../api/bootstrap.php';

final class ClueTestPdo extends PDO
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

function assertClueSame(mixed $expected, mixed $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new RuntimeException($message . ': expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
}

function assertClueTrue(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

/** @param array<string, mixed> $body @param array<string, string> $query */
function clueRequest(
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

function clueToken(string $url, string $key): string
{
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
    $token = $query[$key] ?? null;
    if (!is_string($token) || $token === '') {
        throw new RuntimeException("{$key} token is missing from {$url}");
    }

    return $token;
}

function clueIdentityCookie(string $name): string
{
    return strtolower(str_replace(' ', '-', $name)) . '-cookie';
}

function createClueSchema(PDO $pdo): void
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
        CREATE TABLE clue_games (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            public_id TEXT NOT NULL UNIQUE,
            status TEXT NOT NULL DEFAULT 'waiting',
            max_players INTEGER NOT NULL,
            state TEXT,
            state_version INTEGER NOT NULL DEFAULT 0,
            winner_seat INTEGER,
            termination TEXT,
            started_at TEXT,
            finished_at TEXT,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        );
        CREATE TABLE clue_game_players (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            game_id INTEGER NOT NULL,
            seat_number INTEGER NOT NULL,
            suspect TEXT NOT NULL,
            user_id TEXT,
            guest_profile_id TEXT,
            display_name TEXT NOT NULL,
            recovery_token_hash TEXT UNIQUE,
            joined_at TEXT,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE (game_id, seat_number),
            UNIQUE (game_id, suspect),
            UNIQUE (game_id, user_id),
            UNIQUE (game_id, guest_profile_id)
        );
        CREATE TABLE clue_game_links (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            game_id INTEGER NOT NULL,
            token_hash TEXT NOT NULL UNIQUE,
            created_by_player_id INTEGER,
            expires_at TEXT,
            revoked_at TEXT,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        );
    SQL);
}

/** @param array<string, mixed> $state */
function seedClueState(PDO $pdo, string $gameId, array $state, int $version): void
{
    $statement = $pdo->prepare(<<<'SQL'
        UPDATE clue_games
        SET state = :state, status = 'active', state_version = :version,
            winner_seat = NULL, termination = NULL, finished_at = NULL
        WHERE public_id = :public_id
    SQL);
    $statement->execute([
        'state' => json_encode($state, JSON_THROW_ON_ERROR),
        'version' => $version,
        'public_id' => $gameId,
    ]);
}

$pdo = new ClueTestPdo();
createClueSchema($pdo);
$people = ['Scarlett', 'Mustard', 'White', 'Green', 'Peacock', 'Plum', 'Spectator', 'Recovered'];
$profiles = [];
$insertProfile = $pdo->prepare(<<<'SQL'
    INSERT INTO chess_guest_profiles (id, cookie_token_hash, display_name, expires_at)
    VALUES (:id, :cookie_token_hash, :display_name, '2099-01-01T00:00:00+00:00')
SQL);
foreach ($people as $index => $name) {
    $cookie = clueIdentityCookie($name);
    $id = sprintf('00000000-0000-4000-8000-%012d', $index + 1);
    $profiles[strtolower($name)] = ['id' => $id, 'cookie' => $cookie, 'name' => $name . ' Player'];
    $insertProfile->execute([
        'id' => $id,
        'cookie_token_hash' => hash('sha256', $cookie),
        'display_name' => $name . ' Player',
    ]);
}

$application = new Application(Config::load(dirname(__DIR__)), $pdo);
$definition = clueRequest($application, $profiles['spectator']['cookie'], 'GET', '/v1/clue/definition');
assertClueSame(200, $definition->status, 'definition endpoint succeeds');
assertClueSame(9, count($definition->payload['data']['rooms'] ?? []), 'definition is supplied by Mansion');

$profile = clueRequest($application, $profiles['scarlett']['cookie'], 'GET', '/v1/clue/profile');
assertClueSame(['display_name' => 'Scarlett Player'], $profile->payload['data'] ?? null, 'profile response is minimal');
assertClueSame(false, array_key_exists('cookie_token_hash', $profile->payload['data'] ?? []), 'profile never exposes cookie hashes');

$created = clueRequest($application, $profiles['scarlett']['cookie'], 'POST', '/v1/clue/games', [
    'max_players' => 3,
    'suspect' => 'scarlett',
]);
assertClueSame(201, $created->status, 'three-player game creation succeeds');
$bundle = $created->payload['data'] ?? [];
$gameId = (string) ($bundle['game']['id'] ?? '');
$invite = clueToken((string) ($bundle['play_url'] ?? ''), 'invite');
$scarlettRecovery = (string) ($bundle['rejoin_token'] ?? '');
assertClueSame('waiting', $bundle['game']['status'] ?? null, 'created game waits for players');
assertClueSame(0, $bundle['game']['state_version'] ?? null, 'creation starts at version zero');
assertClueSame(true, array_key_exists('state', $bundle['game'] ?? []), 'waiting game includes state');
assertClueSame(null, $bundle['game']['state'], 'waiting game has null state');
assertClueSame('/clue/game.php?game=' . $gameId, $bundle['spectate_url'] ?? null, 'spectator URL needs no private token');
assertClueSame(hash('sha256', $invite), $pdo->query('SELECT token_hash FROM clue_game_links ORDER BY id LIMIT 1')->fetchColumn(), 'invite is stored hash-only');

$duplicateIdentity = clueRequest($application, $profiles['scarlett']['cookie'], 'POST', '/v1/clue/links/claim', [
    'token' => $invite, 'suspect' => 'mustard',
]);
assertClueSame(409, $duplicateIdentity->status, 'one identity cannot claim twice');
assertClueSame(0, (int) $pdo->query("SELECT state_version FROM clue_games WHERE public_id = '{$gameId}'")->fetchColumn(), 'rejected duplicate does not mutate version');

$mustard = clueRequest($application, $profiles['mustard']['cookie'], 'POST', '/v1/clue/links/claim', [
    'token' => $invite, 'suspect' => 'mustard',
]);
assertClueSame(200, $mustard->status, 'reusable invite accepts second player');
assertClueSame(1, $mustard->payload['data']['game']['state_version'] ?? null, 'seat claim increments version once');
$mustardRecovery = (string) ($mustard->payload['data']['rejoin_token'] ?? '');

$duplicateSuspect = clueRequest($application, $profiles['white']['cookie'], 'POST', '/v1/clue/links/claim', [
    'token' => $invite, 'suspect' => 'mustard',
]);
assertClueSame(409, $duplicateSuspect->status, 'a suspect cannot be duplicated');
assertClueSame(1, (int) $pdo->query("SELECT state_version FROM clue_games WHERE public_id = '{$gameId}'")->fetchColumn(), 'rejected suspect does not mutate version');

$white = clueRequest($application, $profiles['white']['cookie'], 'POST', '/v1/clue/links/claim', [
    'token' => $invite, 'suspect' => 'white',
]);
assertClueSame(2, $white->payload['data']['game']['state_version'] ?? null, 'third claim increments version once');
$full = clueRequest($application, $profiles['green']['cookie'], 'POST', '/v1/clue/links/claim', [
    'token' => $invite, 'suspect' => 'green',
]);
assertClueSame(409, $full->status, 'full table rejects another player');

$nonHost = clueRequest($application, $profiles['mustard']['cookie'], 'POST', "/v1/clue/games/{$gameId}/actions", [
    'type' => 'start', 'expected_version' => 2,
]);
assertClueSame(403, $nonHost->status, 'only host may start');
$started = clueRequest($application, $profiles['scarlett']['cookie'], 'POST', "/v1/clue/games/{$gameId}/actions", [
    'type' => 'start', 'expected_version' => 2,
]);
assertClueSame(200, $started->status, 'host starts with three players');
assertClueSame('active', $started->payload['data']['status'] ?? null, 'start persists active lifecycle');
assertClueSame(3, $started->payload['data']['state_version'] ?? null, 'start increments version once');
$startedState = json_decode((string) $pdo->query("SELECT state FROM clue_games WHERE public_id = '{$gameId}'")->fetchColumn(), true, flags: JSON_THROW_ON_ERROR);

$ownerView = clueRequest($application, $profiles['scarlett']['cookie'], 'GET', "/v1/clue/games/{$gameId}");
$otherView = clueRequest($application, $profiles['mustard']['cookie'], 'GET', "/v1/clue/games/{$gameId}");
$spectatorView = clueRequest($application, $profiles['spectator']['cookie'], 'GET', "/v1/clue/games/{$gameId}");
assertClueTrue(count($ownerView->payload['data']['state']['hand'] ?? []) > 0, 'owner receives a private hand');
assertClueTrue(count($otherView->payload['data']['state']['hand'] ?? []) > 0, 'other player receives only its private hand');
assertClueSame([], $spectatorView->payload['data']['state']['hand'] ?? null, 'spectator receives no hand');
assertClueSame(false, str_contains(json_encode($spectatorView->payload, JSON_THROW_ON_ERROR), 'case_file'), 'raw case file never leaves persistence');
$sparse = clueRequest($application, $profiles['spectator']['cookie'], 'GET', "/v1/clue/games/{$gameId}", [], ['since_version' => '3']);
assertClueSame(false, array_key_exists('state', $sparse->payload['data'] ?? []), 'unchanged polling omits private state');
assertClueSame(3, count($sparse->payload['data']['players'] ?? []), 'unchanged polling retains players');
assertClueSame(false, $sparse->payload['data']['viewer']['owns_seat'] ?? true, 'unchanged polling retains viewer metadata');

$stale = clueRequest($application, $profiles['scarlett']['cookie'], 'POST', "/v1/clue/games/{$gameId}/actions", [
    'type' => 'move', 'expected_version' => 2, 'destination' => 'invalid',
]);
assertClueSame(409, $stale->status, 'stale version wins before action semantics');
$unseated = clueRequest($application, $profiles['spectator']['cookie'], 'POST', "/v1/clue/games/{$gameId}/actions", [
    'type' => 'roll', 'expected_version' => 3,
]);
assertClueSame(403, $unseated->status, 'spectator cannot act');

$roll = clueRequest($application, $profiles['scarlett']['cookie'], 'POST', "/v1/clue/games/{$gameId}/actions", [
    'type' => 'roll', 'expected_version' => 3,
]);
assertClueSame(4, $roll->payload['data']['state_version'] ?? null, 'roll dispatches and increments once');
assertClueSame('move', $roll->payload['data']['state']['phase'] ?? null, 'roll reaches retained domain');

$wrongTurn = clueRequest($application, $profiles['mustard']['cookie'], 'POST', "/v1/clue/games/{$gameId}/actions", [
    'type' => 'end_turn', 'expected_version' => 4,
]);
assertClueSame(409, $wrongTurn->status, 'wrong-turn seated player is rejected');
assertClueSame('not_your_turn', $wrongTurn->payload['error'] ?? null, 'wrong-turn error is stable');
assertClueSame(4, (int) $pdo->query("SELECT state_version FROM clue_games WHERE public_id = '{$gameId}'")->fetchColumn(), 'wrong-turn action rolls back');

$missingVersion = clueRequest($application, $profiles['scarlett']['cookie'], 'POST', "/v1/clue/games/{$gameId}/actions", [
    'type' => 'end_turn',
]);
assertClueSame(422, $missingVersion->status, 'every action requires expected_version');
$unknownAction = clueRequest($application, $profiles['scarlett']['cookie'], 'POST', "/v1/clue/games/{$gameId}/actions", [
    'type' => 'teleport', 'expected_version' => 4,
]);
assertClueSame(422, $unknownAction->status, 'unknown action type is malformed');
$invalidSuspect = clueRequest($application, $profiles['scarlett']['cookie'], 'POST', "/v1/clue/games/{$gameId}/actions", [
    'type' => 'suggest', 'expected_version' => 4, 'suspect' => 'invalid', 'weapon' => 'rope',
]);
assertClueSame(422, $invalidSuspect->status, 'invalid suspect is malformed');
$invalidWeapon = clueRequest($application, $profiles['scarlett']['cookie'], 'POST', "/v1/clue/games/{$gameId}/actions", [
    'type' => 'suggest', 'expected_version' => 4, 'suspect' => 'plum', 'weapon' => 'invalid',
]);
assertClueSame(422, $invalidWeapon->status, 'invalid weapon is malformed');
$invalidRoom = clueRequest($application, $profiles['scarlett']['cookie'], 'POST', "/v1/clue/games/{$gameId}/actions", [
    'type' => 'accuse', 'expected_version' => 4, 'suspect' => 'plum', 'weapon' => 'rope', 'room' => 'invalid',
]);
assertClueSame(422, $invalidRoom->status, 'invalid room is malformed');
$unsupportedMethod = clueRequest($application, $profiles['scarlett']['cookie'], 'GET', "/v1/clue/games/{$gameId}/actions");
assertClueSame(405, $unsupportedMethod->status, 'unsupported action method is rejected cleanly');
assertClueSame(4, (int) $pdo->query("SELECT state_version FROM clue_games WHERE public_id = '{$gameId}'")->fetchColumn(), 'malformed actions do not mutate state');

$moveState = $startedState;
$moveState['phase'] = 'move';
$moveState['dice'] = [6, 6];
seedClueState($pdo, $gameId, $moveState, 10);
$moveGame = ClueGame::fromState($moveState, new Mansion(), new SecureRandomizer());
$destination = $moveGame->viewFor(1)['options']['destinations'][0] ?? null;
assertClueTrue(is_string($destination), 'seeded move has a legal destination');
$moved = clueRequest($application, $profiles['scarlett']['cookie'], 'POST', "/v1/clue/games/{$gameId}/actions", [
    'type' => 'move', 'expected_version' => 10, 'destination' => $destination,
]);
assertClueSame(11, $moved->payload['data']['state_version'] ?? null, 'move dispatches and persists');

$passageState = $startedState;
$passageState['phase'] = 'start';
$passageState['tokens']['scarlett'] = 'study';
seedClueState($pdo, $gameId, $passageState, 20);
$passage = clueRequest($application, $profiles['scarlett']['cookie'], 'POST', "/v1/clue/games/{$gameId}/actions", [
    'type' => 'passage', 'expected_version' => 20,
]);
assertClueSame('kitchen', $passage->payload['data']['state']['tokens']['scarlett'] ?? null, 'passage dispatches to retained domain');

$suggestState = $startedState;
$suggestState['phase'] = 'suggest';
$suggestState['tokens']['scarlett'] = 'kitchen';
seedClueState($pdo, $gameId, $suggestState, 30);
$suggested = clueRequest($application, $profiles['scarlett']['cookie'], 'POST', "/v1/clue/games/{$gameId}/actions", [
    'type' => 'suggest', 'expected_version' => 30, 'suspect' => 'plum', 'weapon' => 'rope',
]);
assertClueSame(31, $suggested->payload['data']['state_version'] ?? null, 'suggest dispatches and persists');
assertClueSame('suggest', $suggested->payload['data']['state']['log'][0]['type'] ?? null, 'suggestion is recorded by retained domain');

$showState = $startedState;
$showState['phase'] = 'disprove';
$showCard = (string) ($showState['detectives'][1]['hand'][0] ?? '');
assertClueTrue($showCard !== '', 'responder has a card for show mapping');
$suspect = in_array($showCard, array_column(Suspect::cases(), 'value'), true) ? $showCard : 'plum';
$weapon = in_array($showCard, array_column(Weapon::cases(), 'value'), true) ? $showCard : 'rope';
$room = in_array($showCard, array_column(Room::cases(), 'value'), true) ? $showCard : 'kitchen';
$showState['pending'] = [
    'suggester_seat' => 1,
    'responder_seat' => 2,
    'suspect' => $suspect,
    'weapon' => $weapon,
    'room' => $room,
];
seedClueState($pdo, $gameId, $showState, 40);
$shown = clueRequest($application, $profiles['mustard']['cookie'], 'POST', "/v1/clue/games/{$gameId}/actions", [
    'type' => 'show_card', 'expected_version' => 40, 'card_id' => $showCard,
]);
assertClueSame($showCard, $shown->payload['data']['state']['log'][0]['card'] ?? null, 'responder sees shown card');
$shownSpectator = clueRequest($application, $profiles['spectator']['cookie'], 'GET', "/v1/clue/games/{$gameId}");
assertClueSame(null, $shownSpectator->payload['data']['state']['log'][0]['card'] ?? null, 'spectator sees redacted shown card');

$endState = $startedState;
$endState['phase'] = 'end';
seedClueState($pdo, $gameId, $endState, 50);
$ended = clueRequest($application, $profiles['scarlett']['cookie'], 'POST', "/v1/clue/games/{$gameId}/actions", [
    'type' => 'end_turn', 'expected_version' => 50,
]);
assertClueSame(2, $ended->payload['data']['state']['turn_seat'] ?? null, 'end_turn advances persistent turn');

$accuseState = $startedState;
$accuseState['phase'] = 'start';
seedClueState($pdo, $gameId, $accuseState, 60);
$solution = $accuseState['case_file'];
$wrongSuspect = $solution['suspect'] === 'plum' ? 'scarlett' : 'plum';
$accused = clueRequest($application, $profiles['scarlett']['cookie'], 'POST', "/v1/clue/games/{$gameId}/actions", [
    'type' => 'accuse', 'expected_version' => 60,
    'suspect' => $wrongSuspect, 'weapon' => $solution['weapon'], 'room' => $solution['room'],
]);
assertClueSame('eliminated', $accused->payload['data']['state']['detectives'][0]['status'] ?? null, 'accuse dispatches to retained domain');

$finishState = $startedState;
$finishState['phase'] = 'start';
seedClueState($pdo, $gameId, $finishState, 65);
$finished = clueRequest($application, $profiles['scarlett']['cookie'], 'POST', "/v1/clue/games/{$gameId}/actions", [
    'type' => 'accuse', 'expected_version' => 65,
    'suspect' => $solution['suspect'], 'weapon' => $solution['weapon'], 'room' => $solution['room'],
]);
assertClueSame('finished', $finished->payload['data']['status'] ?? null, 'correct accusation finishes game');
assertClueSame(66, $finished->payload['data']['state_version'] ?? null, 'finishing action increments once');
assertClueSame(1, $finished->payload['data']['winner_seat'] ?? null, 'correct accuser is durable winner');
assertClueSame('solved', $finished->payload['data']['termination'] ?? null, 'solved termination is durable');
$reloadedApplication = new Application(Config::load(dirname(__DIR__)), $pdo);
$reloadedFinished = clueRequest($reloadedApplication, $profiles['spectator']['cookie'], 'GET', "/v1/clue/games/{$gameId}");
assertClueSame('finished', $reloadedFinished->payload['data']['status'] ?? null, 'finished lifecycle survives repository reload');
assertClueSame($solution, $reloadedFinished->payload['data']['state']['solution'] ?? null, 'finished spectator view reveals retained solution');

$leaveState = $startedState;
seedClueState($pdo, $gameId, $leaveState, 70);
$left = clueRequest($application, $profiles['scarlett']['cookie'], 'POST', "/v1/clue/games/{$gameId}/actions", [
    'type' => 'leave', 'expected_version' => 70,
]);
assertClueSame('left', $left->payload['data']['state']['detectives'][0]['status'] ?? null, 'active leave persists through domain state');
$reloadedApplication = new Application(Config::load(dirname(__DIR__)), $pdo);
$reloadedLeave = clueRequest($reloadedApplication, $profiles['mustard']['cookie'], 'GET', "/v1/clue/games/{$gameId}");
assertClueSame('left', $reloadedLeave->payload['data']['state']['detectives'][0]['status'] ?? null, 'active leave survives repository reload');
assertClueSame(71, $reloadedLeave->payload['data']['state_version'] ?? null, 'reloaded leave keeps its single increment');

$rejoined = clueRequest($application, $profiles['recovered']['cookie'], 'POST', '/v1/clue/rejoin', [
    'token' => $scarlettRecovery, 'game_id' => $gameId,
]);
assertClueSame(200, $rejoined->status, 'seat recovery succeeds');
assertClueSame(1, $rejoined->payload['data']['game']['viewer']['seat_number'] ?? null, 'recovery preserves seat');
$rotated = (string) ($rejoined->payload['data']['rejoin_token'] ?? '');
assertClueTrue($rotated !== '' && $rotated !== $scarlettRecovery, 'recovery rotates credential');
assertClueSame(404, clueRequest($application, $profiles['scarlett']['cookie'], 'POST', '/v1/clue/rejoin', ['token' => $scarlettRecovery])->status, 'old recovery credential is invalid');
$rejoinInvite = clueToken((string) ($rejoined->payload['data']['play_url'] ?? ''), 'invite');
assertClueTrue($rejoinInvite !== $rotated, 'recovery bundle keeps invitation and recovery credentials distinct');

$renamed = clueRequest($application, $profiles['mustard']['cookie'], 'PATCH', '/v1/clue/profile', ['display_name' => 'Mustard Renamed']);
assertClueSame(['display_name' => 'Mustard Renamed'], $renamed->payload['data'] ?? null, 'safe profile update response');
$renamedGame = clueRequest($application, $profiles['spectator']['cookie'], 'GET', "/v1/clue/games/{$gameId}");
assertClueSame('Mustard Renamed', $renamedGame->payload['data']['players'][1]['display_name'] ?? null, 'profile name propagates to persistent seats');

$createdSix = clueRequest($application, $profiles['scarlett']['cookie'], 'POST', '/v1/clue/games', [
    'max_players' => 6, 'suspect' => 'scarlett',
]);
$sixId = (string) $createdSix->payload['data']['game']['id'];
$sixInvite = clueToken((string) $createdSix->payload['data']['play_url'], 'invite');
foreach (['mustard', 'white', 'green', 'peacock', 'plum'] as $suspectName) {
    $joined = clueRequest($application, $profiles[$suspectName]['cookie'], 'POST', '/v1/clue/links/claim', [
        'token' => $sixInvite, 'suspect' => $suspectName,
    ]);
    assertClueSame(200, $joined->status, "six-player claim {$suspectName}");
}
$sixStarted = clueRequest($application, $profiles['scarlett']['cookie'], 'POST', "/v1/clue/games/{$sixId}/actions", [
    'type' => 'start', 'expected_version' => 5,
]);
assertClueSame(6, count($sixStarted->payload['data']['players'] ?? []), 'six-player host start succeeds');
assertClueSame('active', $sixStarted->payload['data']['status'] ?? null, 'six-player game persists active status');

$mismatch = clueRequest($application, $profiles['spectator']['cookie'], 'POST', '/v1/clue/rejoin', [
    'token' => $mustardRecovery, 'game_id' => $sixId,
]);
assertClueSame(409, $mismatch->status, 'recovery credential is bound to its original game');

$waiting = clueRequest($application, $profiles['green']['cookie'], 'POST', '/v1/clue/games', [
    'max_players' => 4, 'suspect' => 'green',
]);
$waitingId = (string) $waiting->payload['data']['game']['id'];
$waitingInvite = clueToken((string) $waiting->payload['data']['play_url'], 'invite');
$insufficient = clueRequest($application, $profiles['green']['cookie'], 'POST', "/v1/clue/games/{$waitingId}/actions", [
    'type' => 'start', 'expected_version' => 0,
]);
assertClueSame(409, $insufficient->status, 'host cannot start below three players');

$expiring = clueRequest($application, $profiles['green']['cookie'], 'POST', "/v1/clue/games/{$waitingId}/links", ['expires_in_seconds' => 1]);
assertClueSame(201, $expiring->status, 'host creates an invitation link');
$expiredToken = clueToken((string) $expiring->payload['data']['play_url'], 'invite');
$pdo->prepare('UPDATE clue_game_links SET expires_at = :expired WHERE token_hash = :token_hash')->execute([
    'expired' => '2000-01-01T00:00:00+00:00',
    'token_hash' => hash('sha256', $expiredToken),
]);
$expired = clueRequest($application, $profiles['peacock']['cookie'], 'POST', '/v1/clue/links/claim', [
    'token' => $expiredToken, 'suspect' => 'peacock',
]);
assertClueSame(410, $expired->status, 'expired invitation cannot mutate state');
assertClueSame(0, (int) $pdo->query("SELECT state_version FROM clue_games WHERE public_id = '{$waitingId}'")->fetchColumn(), 'expired invitation preserves version');

$revoking = clueRequest($application, $profiles['green']['cookie'], 'POST', "/v1/clue/games/{$waitingId}/links");
$revokedToken = clueToken((string) $revoking->payload['data']['play_url'], 'invite');
$pdo->prepare('UPDATE clue_game_links SET revoked_at = now() WHERE token_hash = :token_hash')->execute([
    'token_hash' => hash('sha256', $revokedToken),
]);
$revoked = clueRequest($application, $profiles['peacock']['cookie'], 'POST', '/v1/clue/links/claim', [
    'token' => $revokedToken, 'suspect' => 'peacock',
]);
assertClueSame(409, $revoked->status, 'revoked invitation cannot mutate state');

$waitingJoined = clueRequest($application, $profiles['peacock']['cookie'], 'POST', '/v1/clue/links/claim', [
    'token' => $waitingInvite, 'suspect' => 'peacock',
]);
assertClueSame(1, $waitingJoined->payload['data']['game']['host_seat'] ?? null, 'initial host remains seat one before leaving');
$hostLeft = clueRequest($application, $profiles['green']['cookie'], 'POST', "/v1/clue/games/{$waitingId}/actions", [
    'type' => 'leave', 'expected_version' => 1,
]);
assertClueSame(2, $hostLeft->payload['data']['host_seat'] ?? null, 'lowest remaining waiting seat becomes host');
$abandoned = clueRequest($application, $profiles['peacock']['cookie'], 'POST', "/v1/clue/games/{$waitingId}/actions", [
    'type' => 'leave', 'expected_version' => 2,
]);
assertClueSame('abandoned', $abandoned->payload['data']['status'] ?? null, 'empty waiting table becomes abandoned');
assertClueSame(true, array_key_exists('host_seat', $abandoned->payload['data'] ?? []), 'abandoned response includes host metadata');
assertClueSame(null, $abandoned->payload['data']['host_seat'], 'abandoned table has no host');

$expiryLink = clueRequest($application, $profiles['recovered']['cookie'], 'POST', "/v1/clue/games/{$gameId}/links", ['expires_in_seconds' => 1]);
assertClueSame(409, $expiryLink->status, 'active game cannot create invitations');
assertClueTrue($mustardRecovery !== '', 'joined seats receive recovery credentials');

unset($_COOKIE['wowie_chess_guest']);
fwrite(STDOUT, "Clue multiplayer repository/API regressions passed.\n");
