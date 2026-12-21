#!/usr/bin/env php
<?php

declare(strict_types=1);

use Wowie\Api\Database\SchemaVersionMinter;

require __DIR__ . '/../api/bootstrap.php';

$root = dirname(__DIR__);
$postgres = $root . '/docs/postgres';
$expectedVersion = 35;
$expectedHash = '94bbb91358d938ab7f1693d00aa8d4682e6995fa3bf1ee8a6d5270ab85666715';
$failures = [];

function checkBackgammonSchema(mixed $expected, mixed $actual, string $message): void
{
    global $failures;
    if ($expected !== $actual) {
        $failures[] = "{$message}: expected " . var_export($expected, true) . ', got ' . var_export($actual, true);
    }
}

function checkBackgammonPattern(string $pattern, string $sql, string $message): void
{
    checkBackgammonSchema(1, preg_match($pattern, $sql), $message);
}

$chain = json_decode(
    (string) file_get_contents($postgres . '/migration-chain.json'),
    true,
    flags: JSON_THROW_ON_ERROR,
);
$versions = $chain['versions'] ?? [];
$tail = $versions[count($versions) - 1] ?? [];
$backgammonVersions = array_values(array_filter(
    $versions,
    static fn (array $version): bool => ($version['version'] ?? null) === $expectedVersion,
));
checkBackgammonSchema(1, count($backgammonVersions), 'Backgammon schema version exists uniquely');
$backgammonVersion = $backgammonVersions[0] ?? [];
$update = $backgammonVersion['updates'][0] ?? [];

checkBackgammonSchema(1, count($backgammonVersion['updates'] ?? []), 'Backgammon schema update count');
checkBackgammonSchema('updates/035_backgammon_games.sql', $update['file'] ?? null, 'Backgammon schema update file');

$migrationPath = $postgres . '/updates/035_backgammon_games.sql';
$actualHash = hash_file('sha256', $migrationPath);
if ($actualHash !== $expectedHash) {
    $failures[] = "Backgammon migration hash mismatch: expected {$expectedHash}, actual hash_file('sha256') value {$actualHash}";
}
checkBackgammonSchema($actualHash, $update['sha256'] ?? null, 'Backgammon chain checksum');

$currentVersion = $tail['version'] ?? null;
checkBackgammonSchema(true, is_int($currentVersion) && $currentVersion >= $expectedVersion, 'chain includes Backgammon version or later');
checkBackgammonSchema((string) $currentVersion, trim((string) file_get_contents($postgres . '/VERSION')), 'VERSION pin matches chain tail');
try {
    checkBackgammonSchema($currentVersion, SchemaVersionMinter::validateDefinition($postgres)['targetVersion'], 'validated target version');
} catch (Throwable $error) {
    $failures[] = 'migration chain does not validate: ' . $error->getMessage();
}

$sql = (string) file_get_contents($migrationPath);
checkBackgammonSchema(4, preg_match_all('/^CREATE TABLE /m', $sql), 'migration creates exactly four tables');
foreach (['backgammon_games', 'backgammon_game_players', 'backgammon_game_links', 'backgammon_game_turns'] as $table) {
    checkBackgammonSchema(true, str_contains($sql, "CREATE TABLE {$table}"), "migration creates {$table}");
}
checkBackgammonPattern(
    "/CREATE TABLE backgammon_games \\(.*?id bigserial PRIMARY KEY.*?public_id uuid NOT NULL UNIQUE DEFAULT gen_random_uuid\\(\\).*?CHECK \\(status IN \\('waiting', 'active', 'finished'\\)\\).*?state jsonb,.*?state_version integer NOT NULL DEFAULT 0 CHECK \\(state_version >= 0\\).*?winner_color text CHECK \\(winner_color IN \\('white', 'black'\\)\\).*?termination text CHECK \\(termination IN \\('borne_off', 'resigned'\\)\\).*?win_type text CHECK \\(win_type IN \\('single', 'gammon', 'backgammon'\\)\\).*?created_at timestamptz NOT NULL DEFAULT now\\(\\).*?updated_at timestamptz NOT NULL DEFAULT now\\(\\).*?finished_at timestamptz/s",
    $sql,
    'games table matches the lifecycle and state contract',
);
checkBackgammonPattern(
    "/CREATE TABLE backgammon_game_players \\(.*?id bigserial PRIMARY KEY.*?game_id bigint NOT NULL REFERENCES backgammon_games\\(id\\) ON DELETE CASCADE.*?color text NOT NULL CHECK \\(color IN \\('white', 'black'\\)\\).*?user_id uuid REFERENCES users\\(id\\) ON DELETE SET NULL.*?guest_profile_id uuid REFERENCES chess_guest_profiles\\(id\\) ON DELETE SET NULL.*?display_name text NOT NULL DEFAULT ''.*?recovery_token_hash char\\(64\\) UNIQUE.*?joined_at timestamptz.*?created_at timestamptz NOT NULL DEFAULT now\\(\\).*?UNIQUE \\(game_id, color\\)/s",
    $sql,
    'players table matches the seats, identities, and recovery contract',
);
checkBackgammonPattern(
    "/CREATE TABLE backgammon_game_links \\(.*?id bigserial PRIMARY KEY.*?game_id bigint NOT NULL REFERENCES backgammon_games\\(id\\) ON DELETE CASCADE.*?token_hash char\\(64\\) NOT NULL UNIQUE.*?seat_color text CHECK \\(seat_color IN \\('white', 'black'\\)\\).*?created_by_player_id bigint REFERENCES backgammon_game_players\\(id\\) ON DELETE SET NULL.*?claimed_by_player_id bigint REFERENCES backgammon_game_players\\(id\\) ON DELETE SET NULL.*?claimed_at timestamptz.*?expires_at timestamptz.*?created_at timestamptz NOT NULL DEFAULT now\\(\\)/s",
    $sql,
    'links table matches the invitation contract',
);
checkBackgammonPattern(
    "/CREATE TABLE backgammon_game_turns \\(.*?id bigserial PRIMARY KEY.*?game_id bigint NOT NULL REFERENCES backgammon_games\\(id\\) ON DELETE CASCADE.*?turn_number integer NOT NULL CHECK \\(turn_number > 0\\).*?color text NOT NULL CHECK \\(color IN \\('white', 'black'\\)\\).*?turn jsonb NOT NULL.*?played_at timestamptz NOT NULL DEFAULT now\\(\\).*?UNIQUE \\(game_id, turn_number\\)/s",
    $sql,
    'turns table matches the ordered turn contract',
);
checkBackgammonSchema(4, preg_match_all('/^CREATE INDEX /m', $sql), 'migration creates exactly four indexes');
foreach ([
    'backgammon_game_players_user_idx',
    'backgammon_game_players_guest_idx',
    'backgammon_game_links_game_idx',
    'backgammon_games_status_updated_idx',
] as $index) {
    checkBackgammonSchema(true, str_contains($sql, "CREATE INDEX {$index}"), "migration creates {$index}");
}

$schema = (string) file_get_contents($postgres . '/SCHEMA.md');
$marker = strtok($schema, "\n");
checkBackgammonSchema("<!-- schema-version: {$currentVersion} -->", $marker, 'SCHEMA.md marker');
checkBackgammonSchema(true, str_contains($schema, "current release pin is **version {$currentVersion}**"), 'SCHEMA.md pin text');
checkBackgammonSchema(true, str_contains($schema, "## Current version {$currentVersion} inventory"), 'SCHEMA.md inventory heading');
checkBackgammonSchema(true, str_contains($schema, '| 35 | `035_backgammon_games.sql` |'), 'SCHEMA.md migration history');
foreach (['backgammon_games', 'backgammon_game_players', 'backgammon_game_links', 'backgammon_game_turns'] as $table) {
    checkBackgammonSchema(true, str_contains($schema, "`{$table}`"), "SCHEMA.md lists {$table}");
}
checkBackgammonSchema(true, str_contains($schema, '## Backgammon game storage'), 'SCHEMA.md documents Backgammon storage');

if ($failures !== []) {
    fwrite(STDERR, implode("\n", $failures) . "\n");
    exit(1);
}

fwrite(STDOUT, "Backgammon schema regressions passed.\n");
