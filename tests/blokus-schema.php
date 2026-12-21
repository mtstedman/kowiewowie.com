#!/usr/bin/env php
<?php

declare(strict_types=1);

$root = dirname(__DIR__);
$postgres = $root . '/docs/postgres';
$expectedHash = 'dc9635426c04fb157cf9b7a63a40b87d8bdb1a74aedc8696e296a6aeb861747c';
$failures = [];

function checkBlokusSchema(mixed $expected, mixed $actual, string $message): void
{
    global $failures;
    if ($expected !== $actual) {
        $failures[] = "{$message}: expected " . var_export($expected, true) . ', got ' . var_export($actual, true);
    }
}

function checkBlokusPattern(string $pattern, string $sql, string $message): void
{
    checkBlokusSchema(1, preg_match($pattern, $sql), $message);
}

$chain = json_decode(
    (string) file_get_contents($postgres . '/migration-chain.json'),
    true,
    flags: JSON_THROW_ON_ERROR,
);
$versions = $chain['versions'] ?? [];
$tail = $versions[count($versions) - 1] ?? [];
$blokusVersions = array_values(array_filter(
    $versions,
    static fn (array $version): bool => ($version['version'] ?? null) === 32,
));
checkBlokusSchema(1, count($blokusVersions), 'version 32 exists uniquely');
$blokusVersion = $blokusVersions[0] ?? [];
$update = $blokusVersion['updates'][0] ?? [];

checkBlokusSchema(1, count($blokusVersion['updates'] ?? []), 'version 32 update count');
checkBlokusSchema('updates/032_blokus_games.sql', $update['file'] ?? null, 'version 32 update file');

$migrationPath = $postgres . '/updates/032_blokus_games.sql';
$actualHash = hash_file('sha256', $migrationPath);
if ($actualHash !== $expectedHash) {
    $failures[] = "blokus migration hash mismatch: expected {$expectedHash}, actual hash_file('sha256') value {$actualHash}";
}
checkBlokusSchema($actualHash, $update['sha256'] ?? null, 'version 32 chain checksum');

$currentVersion = $tail['version'] ?? null;
checkBlokusSchema(true, is_int($currentVersion) && $currentVersion >= 32, 'chain includes version 32 or later');
$version = trim((string) file_get_contents($postgres . '/VERSION'));
checkBlokusSchema((string) $currentVersion, $version, 'VERSION pin matches chain tail');

$sql = (string) file_get_contents($migrationPath);
foreach (['blokus_games', 'blokus_game_players', 'blokus_game_links', 'blokus_game_moves'] as $table) {
    checkBlokusSchema(true, str_contains($sql, "CREATE TABLE {$table}"), "migration creates {$table}");
}

checkBlokusPattern(
    "/CREATE TABLE blokus_games \\(.*?id uuid PRIMARY KEY DEFAULT gen_random_uuid\\(\\).*?public_id uuid NOT NULL UNIQUE DEFAULT gen_random_uuid\\(\\).*?CHECK \\(status IN \\('waiting', 'active', 'finished'\\)\\).*?state jsonb NOT NULL.*?state_version integer NOT NULL DEFAULT 0 CHECK \\(state_version >= 0\\)/s",
    $sql,
    'games use UUIDs and validate status and state version',
);
checkBlokusPattern(
    "/color text NOT NULL CHECK \\(color IN \\('blue', 'yellow', 'red', 'green'\\)\\).*?CHECK \\(num_nonnulls\\(user_id, guest_profile_id\\) <= 1\\).*?UNIQUE \\(game_id, color\\).*?UNIQUE \\(game_id, user_id\\).*?UNIQUE \\(game_id, guest_profile_id\\)/s",
    $sql,
    'four color seats and per-game identities are unique',
);
checkBlokusPattern(
    "/game_id uuid NOT NULL REFERENCES blokus_games\\(id\\) ON DELETE CASCADE.*?user_id uuid REFERENCES users\\(id\\) ON DELETE SET NULL.*?guest_profile_id uuid REFERENCES chess_guest_profiles\\(id\\) ON DELETE SET NULL/s",
    $sql,
    'players use shared identities and cascade with the game',
);
checkBlokusPattern(
    "/rejoin_token_hash text UNIQUE.*?CHECK \\(rejoin_token_hash IS NULL OR rejoin_token_hash ~ '\^\\[a-f0-9\\]\\{64\\}\\$'\\)/s",
    $sql,
    'rejoin credentials are nullable unique SHA-256 hashes',
);
checkBlokusPattern(
    "/CREATE TABLE blokus_game_links \\(.*?token_hash text NOT NULL UNIQUE.*?purpose text NOT NULL CHECK \\(purpose IN \\('play', 'spectate'\\)\\)/s",
    $sql,
    'links store unique play or spectate token hashes',
);
checkBlokusPattern(
    "/CREATE TABLE blokus_game_moves \\(.*?turn integer NOT NULL CHECK \\(turn >= 0\\).*?color text NOT NULL CHECK \\(color IN \\('blue', 'yellow', 'red', 'green'\\)\\).*?placement jsonb NOT NULL.*?state_before jsonb NOT NULL.*?UNIQUE \\(game_id, turn\\)/s",
    $sql,
    'moves preserve ordered placement and prior state data',
);
foreach ([
    'blokus_games_status_updated_idx',
    'blokus_game_players_game_idx',
    'blokus_game_players_user_idx',
    'blokus_game_players_guest_idx',
    'blokus_game_links_game_idx',
] as $index) {
    checkBlokusSchema(true, str_contains($sql, "CREATE INDEX {$index}"), "migration creates {$index}");
}

$schema = (string) file_get_contents($postgres . '/SCHEMA.md');
$marker = strtok($schema, "\n");
checkBlokusSchema("<!-- schema-version: {$currentVersion} -->", $marker, 'SCHEMA.md marker');
checkBlokusSchema(true, str_contains($schema, "## Current version {$currentVersion} inventory"), 'SCHEMA.md inventory heading');
checkBlokusSchema(true, str_contains($schema, '| 32 | `032_blokus_games.sql` |'), 'SCHEMA.md migration history');
foreach (['blokus_games', 'blokus_game_players', 'blokus_game_links', 'blokus_game_moves'] as $table) {
    checkBlokusSchema(true, str_contains($schema, "`{$table}`"), "SCHEMA.md lists {$table}");
}

if ($failures !== []) {
    fwrite(STDERR, implode("\n", $failures) . "\n");
    exit(1);
}

fwrite(STDOUT, "Blokus schema regressions passed.\n");
