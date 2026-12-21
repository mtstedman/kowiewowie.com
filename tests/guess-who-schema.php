#!/usr/bin/env php
<?php

declare(strict_types=1);

$root = dirname(__DIR__);
$postgres = $root . '/docs/postgres';
$expectedVersion = 33;
$expectedHash = '7c149aedfcf2e565c38583dc4365bbf6fc8bc282c743cef96b7d656b68755c7c';
$failures = [];

function checkGuessWhoSchema(mixed $expected, mixed $actual, string $message): void
{
    global $failures;
    if ($expected !== $actual) {
        $failures[] = "{$message}: expected " . var_export($expected, true) . ', got ' . var_export($actual, true);
    }
}

function checkGuessWhoPattern(string $pattern, string $sql, string $message): void
{
    checkGuessWhoSchema(1, preg_match($pattern, $sql), $message);
}

$chain = json_decode(
    (string) file_get_contents($postgres . '/migration-chain.json'),
    true,
    flags: JSON_THROW_ON_ERROR,
);
$versions = $chain['versions'] ?? [];
$tail = $versions[count($versions) - 1] ?? [];
$guessWhoVersions = array_values(array_filter(
    $versions,
    static fn (array $version): bool => ($version['version'] ?? null) === $expectedVersion,
));
checkGuessWhoSchema(1, count($guessWhoVersions), 'Guess Who schema version exists uniquely');
$guessWhoVersion = $guessWhoVersions[0] ?? [];
$update = $guessWhoVersion['updates'][0] ?? [];

checkGuessWhoSchema(1, count($guessWhoVersion['updates'] ?? []), 'Guess Who schema update count');
checkGuessWhoSchema('updates/033_guess_who_games.sql', $update['file'] ?? null, 'Guess Who schema update file');

$migrationPath = $postgres . '/updates/033_guess_who_games.sql';
$actualHash = hash_file('sha256', $migrationPath);
if ($actualHash !== $expectedHash) {
    $failures[] = "Guess Who migration hash mismatch: expected {$expectedHash}, actual hash_file('sha256') value {$actualHash}";
}
checkGuessWhoSchema($actualHash, $update['sha256'] ?? null, 'Guess Who chain checksum');

$currentVersion = $tail['version'] ?? null;
checkGuessWhoSchema(true, is_int($currentVersion) && $currentVersion >= $expectedVersion, 'chain includes Guess Who version or later');
$version = trim((string) file_get_contents($postgres . '/VERSION'));
checkGuessWhoSchema((string) $currentVersion, $version, 'VERSION pin matches chain tail');

$sql = (string) file_get_contents($migrationPath);
checkGuessWhoSchema(3, preg_match_all('/^CREATE TABLE /m', $sql), 'migration creates exactly three tables');
foreach (['guess_who_games', 'guess_who_game_players', 'guess_who_game_links'] as $table) {
    checkGuessWhoSchema(true, str_contains($sql, "CREATE TABLE {$table}"), "migration creates {$table}");
}
checkGuessWhoSchema(false, str_contains($sql, 'guess_who_game_moves'), 'migration has no moves table');
checkGuessWhoSchema(false, str_contains($sql, '_clock'), 'migration has no clock columns');
checkGuessWhoSchema(false, str_contains($sql, 'takeback'), 'migration has no takeback columns');

checkGuessWhoPattern(
    "/CREATE TABLE guess_who_games \\(.*?id bigserial PRIMARY KEY.*?public_id uuid NOT NULL UNIQUE DEFAULT gen_random_uuid\\(\\).*?CHECK \\(status IN \\('waiting', 'active', 'finished'\\)\\).*?state jsonb NOT NULL.*?state_version integer NOT NULL DEFAULT 0 CHECK \\(state_version >= 0\\).*?winner_color text CHECK \\(winner_color IN \\('red', 'blue'\\)\\).*?CHECK \\(termination IN \\('correct_guess', 'wrong_guess', 'resignation'\\)\\).*?created_at timestamptz NOT NULL DEFAULT now\\(\\).*?updated_at timestamptz NOT NULL DEFAULT now\\(\\).*?finished_at timestamptz/s",
    $sql,
    'games table matches the lifecycle and state contract',
);
checkGuessWhoPattern(
    "/CREATE TABLE guess_who_game_players \\(.*?id bigserial PRIMARY KEY.*?game_id bigint NOT NULL REFERENCES guess_who_games\\(id\\) ON DELETE CASCADE.*?color text NOT NULL CHECK \\(color IN \\('red', 'blue'\\)\\).*?user_id uuid REFERENCES users\\(id\\) ON DELETE SET NULL.*?guest_profile_id uuid REFERENCES chess_guest_profiles\\(id\\) ON DELETE SET NULL.*?display_name text NOT NULL DEFAULT ''.*?recovery_token_hash char\\(64\\) UNIQUE.*?joined_at timestamptz.*?created_at timestamptz NOT NULL DEFAULT now\\(\\).*?UNIQUE \\(game_id, color\\)/s",
    $sql,
    'players table matches the identity and seat contract',
);
checkGuessWhoPattern(
    "/CREATE TABLE guess_who_game_links \\(.*?id bigserial PRIMARY KEY.*?game_id bigint NOT NULL REFERENCES guess_who_games\\(id\\) ON DELETE CASCADE.*?token_hash char\\(64\\) NOT NULL UNIQUE.*?link_type text NOT NULL DEFAULT 'play' CHECK \\(link_type IN \\('play', 'spectate'\\)\\).*?seat_color text CHECK \\(seat_color IN \\('red', 'blue'\\)\\).*?created_by_player_id bigint REFERENCES guess_who_game_players\\(id\\) ON DELETE SET NULL.*?claimed_by_player_id bigint REFERENCES guess_who_game_players\\(id\\) ON DELETE SET NULL.*?claimed_at timestamptz.*?expires_at timestamptz.*?revoked_at timestamptz.*?created_at timestamptz NOT NULL DEFAULT now\\(\\)/s",
    $sql,
    'links table matches the invitation contract',
);

checkGuessWhoSchema(4, preg_match_all('/^CREATE INDEX /m', $sql), 'migration creates exactly four indexes');
foreach ([
    'guess_who_game_players_user_idx',
    'guess_who_game_players_guest_idx',
    'guess_who_game_links_game_idx',
    'guess_who_games_status_updated_idx',
] as $index) {
    checkGuessWhoSchema(true, str_contains($sql, "CREATE INDEX {$index}"), "migration creates {$index}");
}

$schema = (string) file_get_contents($postgres . '/SCHEMA.md');
$marker = strtok($schema, "\n");
checkGuessWhoSchema("<!-- schema-version: {$currentVersion} -->", $marker, 'SCHEMA.md marker');
checkGuessWhoSchema(true, str_contains($schema, "current release pin is **version {$currentVersion}**"), 'SCHEMA.md pin text');
checkGuessWhoSchema(true, str_contains($schema, "## Current version {$currentVersion} inventory"), 'SCHEMA.md inventory heading');
checkGuessWhoSchema(true, str_contains($schema, '| 33 | `033_guess_who_games.sql` |'), 'SCHEMA.md migration history');
foreach (['guess_who_games', 'guess_who_game_players', 'guess_who_game_links'] as $table) {
    checkGuessWhoSchema(true, str_contains($schema, "`{$table}`"), "SCHEMA.md lists {$table}");
}

if ($failures !== []) {
    fwrite(STDERR, implode("\n", $failures) . "\n");
    exit(1);
}

fwrite(STDOUT, "Guess Who schema regressions passed.\n");
