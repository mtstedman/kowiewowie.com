#!/usr/bin/env php
<?php

declare(strict_types=1);

use Wowie\Api\Database\SchemaVersionMinter;

require __DIR__ . '/../api/bootstrap.php';

$root = dirname(__DIR__);
$postgres = $root . '/docs/postgres';
$expectedVersion = 34;
$expectedHash = 'e27cf845c7f23e4811a8e933a8fc1a46075e0e16c57641601be1752da0d451bd';
$failures = [];

function checkClueSchema(mixed $expected, mixed $actual, string $message): void
{
    global $failures;
    if ($expected !== $actual) {
        $failures[] = "{$message}: expected " . var_export($expected, true) . ', got ' . var_export($actual, true);
    }
}

function checkCluePattern(string $pattern, string $sql, string $message): void
{
    checkClueSchema(1, preg_match($pattern, $sql), $message);
}

$chain = json_decode(
    (string) file_get_contents($postgres . '/migration-chain.json'),
    true,
    flags: JSON_THROW_ON_ERROR,
);
$versions = $chain['versions'] ?? [];
$tail = $versions[count($versions) - 1] ?? [];
$clueVersions = array_values(array_filter(
    $versions,
    static fn (array $version): bool => ($version['version'] ?? null) === $expectedVersion,
));
checkClueSchema(1, count($clueVersions), 'Clue schema version exists uniquely');
$clueVersion = $clueVersions[0] ?? [];
$update = $clueVersion['updates'][0] ?? [];

checkClueSchema(1, count($clueVersion['updates'] ?? []), 'Clue schema update count');
checkClueSchema('updates/034_clue_games.sql', $update['file'] ?? null, 'Clue schema update file');

$migrationPath = $postgres . '/updates/034_clue_games.sql';
$actualHash = hash_file('sha256', $migrationPath);
if ($actualHash !== $expectedHash) {
    $failures[] = "Clue migration hash mismatch: expected {$expectedHash}, actual hash_file('sha256') value {$actualHash}";
}
checkClueSchema($actualHash, $update['sha256'] ?? null, 'Clue chain checksum');

$currentVersion = $tail['version'] ?? null;
checkClueSchema(true, is_int($currentVersion) && $currentVersion >= $expectedVersion, 'chain includes Clue version or later');
checkClueSchema((string) $currentVersion, trim((string) file_get_contents($postgres . '/VERSION')), 'VERSION pin matches chain tail');
try {
    checkClueSchema($currentVersion, SchemaVersionMinter::validateDefinition($postgres)['targetVersion'], 'validated target version');
} catch (Throwable $error) {
    $failures[] = 'migration chain does not validate: ' . $error->getMessage();
}

$sql = (string) file_get_contents($migrationPath);
checkClueSchema(3, preg_match_all('/^CREATE TABLE /m', $sql), 'migration creates exactly three tables');
foreach (['clue_games', 'clue_game_players', 'clue_game_links'] as $table) {
    checkClueSchema(true, str_contains($sql, "CREATE TABLE {$table}"), "migration creates {$table}");
}
checkCluePattern(
    "/CREATE TABLE clue_games \\(.*?id bigserial PRIMARY KEY.*?public_id uuid NOT NULL UNIQUE DEFAULT gen_random_uuid\\(\\).*?CHECK \\(status IN \\('waiting', 'active', 'finished', 'abandoned'\\)\\).*?max_players integer NOT NULL CHECK \\(max_players BETWEEN 3 AND 6\\).*?state jsonb,.*?state_version integer NOT NULL DEFAULT 0 CHECK \\(state_version >= 0\\).*?winner_seat integer CHECK \\(winner_seat BETWEEN 1 AND 6\\).*?CHECK \\(termination IN \\('solved', 'last_detective'\\)\\).*?started_at timestamptz.*?finished_at timestamptz.*?created_at timestamptz NOT NULL DEFAULT now\\(\\).*?updated_at timestamptz NOT NULL DEFAULT now\\(\\)/s",
    $sql,
    'games table matches the lifecycle and state contract',
);
checkCluePattern(
    "/CREATE TABLE clue_game_players \\(.*?id bigserial PRIMARY KEY.*?game_id bigint NOT NULL REFERENCES clue_games\\(id\\) ON DELETE CASCADE.*?seat_number integer NOT NULL CHECK \\(seat_number BETWEEN 1 AND 6\\).*?CHECK \\(suspect IN \\('scarlett', 'mustard', 'white', 'green', 'peacock', 'plum'\\)\\).*?user_id uuid REFERENCES users\\(id\\) ON DELETE SET NULL.*?guest_profile_id uuid REFERENCES chess_guest_profiles\\(id\\) ON DELETE SET NULL.*?CHECK \\(char_length\\(btrim\\(display_name\\)\\) BETWEEN 1 AND 40\\).*?recovery_token_hash char\\(64\\) UNIQUE.*?joined_at timestamptz.*?created_at timestamptz NOT NULL DEFAULT now\\(\\).*?UNIQUE \\(game_id, seat_number\\).*?UNIQUE \\(game_id, suspect\\).*?UNIQUE \\(game_id, user_id\\).*?UNIQUE \\(game_id, guest_profile_id\\)/s",
    $sql,
    'players table matches the seats, suspects, identities, and recovery contract',
);
checkCluePattern(
    "/CREATE TABLE clue_game_links \\(.*?id bigserial PRIMARY KEY.*?game_id bigint NOT NULL REFERENCES clue_games\\(id\\) ON DELETE CASCADE.*?token_hash char\\(64\\) NOT NULL UNIQUE.*?created_by_player_id bigint REFERENCES clue_game_players\\(id\\) ON DELETE SET NULL.*?expires_at timestamptz.*?revoked_at timestamptz.*?created_at timestamptz NOT NULL DEFAULT now\\(\\)/s",
    $sql,
    'links table matches the invitation contract',
);
checkClueSchema(4, preg_match_all('/^CREATE INDEX /m', $sql), 'migration creates exactly four indexes');
foreach ([
    'clue_game_players_user_idx',
    'clue_game_players_guest_idx',
    'clue_game_links_game_idx',
    'clue_games_status_updated_idx',
] as $index) {
    checkClueSchema(true, str_contains($sql, "CREATE INDEX {$index}"), "migration creates {$index}");
}

$schema = (string) file_get_contents($postgres . '/SCHEMA.md');
$marker = strtok($schema, "\n");
checkClueSchema("<!-- schema-version: {$currentVersion} -->", $marker, 'SCHEMA.md marker');
checkClueSchema(true, str_contains($schema, "current release pin is **version {$currentVersion}**"), 'SCHEMA.md pin text');
checkClueSchema(true, str_contains($schema, "## Current version {$currentVersion} inventory"), 'SCHEMA.md inventory heading');
checkClueSchema(true, str_contains($schema, '| 34 | `034_clue_games.sql` |'), 'SCHEMA.md migration history');
foreach (['clue_games', 'clue_game_players', 'clue_game_links'] as $table) {
    checkClueSchema(true, str_contains($schema, "`{$table}`"), "SCHEMA.md lists {$table}");
}
checkClueSchema(true, str_contains($schema, '`ClueGame::viewFor()`'), 'SCHEMA.md documents private state projection');

if ($failures !== []) {
    fwrite(STDERR, implode("\n", $failures) . "\n");
    exit(1);
}

fwrite(STDOUT, "Clue schema regressions passed.\n");
