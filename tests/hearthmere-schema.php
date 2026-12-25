#!/usr/bin/env php
<?php

declare(strict_types=1);

use Wowie\Api\Database\SchemaVersionMinter;

require __DIR__ . '/../api/bootstrap.php';

$root = dirname(__DIR__);
$postgres = $root . '/docs/postgres';
$expectedVersion = 36;
$expectedHash = '91aa79d39ec49144076710b052d3c2e9d0215ef1ba3459b9eedbed23892fc77f';
$failures = [];

function checkHearthmereSchema(mixed $expected, mixed $actual, string $message): void
{
    global $failures;
    if ($expected !== $actual) {
        $failures[] = "{$message}: expected " . var_export($expected, true) . ', got ' . var_export($actual, true);
    }
}

function checkHearthmerePattern(string $pattern, string $sql, string $message): void
{
    checkHearthmereSchema(1, preg_match($pattern, $sql), $message);
}

$chain = json_decode(
    (string) file_get_contents($postgres . '/migration-chain.json'),
    true,
    flags: JSON_THROW_ON_ERROR,
);
$versions = $chain['versions'] ?? [];
$tail = $versions[count($versions) - 1] ?? [];
$hearthmereVersions = array_values(array_filter(
    $versions,
    static fn (array $version): bool => ($version['version'] ?? null) === $expectedVersion,
));
checkHearthmereSchema(1, count($hearthmereVersions), 'Hearthmere schema version exists uniquely');
$hearthmereVersion = $hearthmereVersions[0] ?? [];
$update = $hearthmereVersion['updates'][0] ?? [];

checkHearthmereSchema(1, count($hearthmereVersion['updates'] ?? []), 'Hearthmere schema update count');
checkHearthmereSchema('updates/036_hearthmere_games.sql', $update['file'] ?? null, 'Hearthmere schema update file');

$migrationPath = $postgres . '/updates/036_hearthmere_games.sql';
$actualHash = hash_file('sha256', $migrationPath);
if ($actualHash !== $expectedHash) {
    $failures[] = "Hearthmere migration hash mismatch: expected {$expectedHash}, actual hash_file('sha256') value {$actualHash}";
}
checkHearthmereSchema($actualHash, $update['sha256'] ?? null, 'Hearthmere chain checksum');

$currentVersion = $tail['version'] ?? null;
checkHearthmereSchema(true, is_int($currentVersion) && $currentVersion >= $expectedVersion, 'chain includes Hearthmere version or later');
checkHearthmereSchema((string) $currentVersion, trim((string) file_get_contents($postgres . '/VERSION')), 'VERSION pin matches chain tail');
try {
    checkHearthmereSchema($currentVersion, SchemaVersionMinter::validateDefinition($postgres)['targetVersion'], 'validated target version');
} catch (Throwable $error) {
    $failures[] = 'migration chain does not validate: ' . $error->getMessage();
}

$sql = (string) file_get_contents($migrationPath);
checkHearthmereSchema(3, preg_match_all('/^CREATE TABLE /m', $sql), 'migration creates exactly three tables');
foreach (['hearthmere_games', 'hearthmere_game_players', 'hearthmere_game_links'] as $table) {
    checkHearthmereSchema(true, str_contains($sql, "CREATE TABLE {$table}"), "migration creates {$table}");
}
checkHearthmerePattern(
    "/CREATE TABLE hearthmere_games \\(.*?id bigserial PRIMARY KEY.*?public_id uuid NOT NULL UNIQUE DEFAULT gen_random_uuid\\(\\).*?CHECK \\(status IN \\('waiting', 'active', 'finished', 'abandoned'\\)\\).*?max_players integer NOT NULL CHECK \\(max_players BETWEEN 2 AND 4\\).*?state jsonb,.*?state_version integer NOT NULL DEFAULT 0 CHECK \\(state_version >= 0\\).*?host_player_id bigint.*?started_at timestamptz.*?finished_at timestamptz.*?created_at timestamptz NOT NULL DEFAULT now\\(\\).*?updated_at timestamptz NOT NULL DEFAULT now\\(\\)/s",
    $sql,
    'games table matches the lifecycle, capacity, state, and host contract',
);
checkHearthmerePattern(
    "/CREATE TABLE hearthmere_game_players \\(.*?id bigserial PRIMARY KEY.*?game_id bigint NOT NULL REFERENCES hearthmere_games\\(id\\) ON DELETE CASCADE.*?seat_number integer NOT NULL CHECK \\(seat_number BETWEEN 0 AND 3\\).*?user_id uuid REFERENCES users\\(id\\) ON DELETE SET NULL.*?guest_profile_id uuid REFERENCES chess_guest_profiles\\(id\\) ON DELETE SET NULL.*?CHECK \\(char_length\\(btrim\\(display_name\\)\\) BETWEEN 1 AND 40\\).*?rejoin_token_hash char\\(64\\) UNIQUE.*?CHECK \\(num_nonnulls\\(user_id, guest_profile_id\\) <= 1\\).*?UNIQUE \\(game_id, seat_number\\).*?UNIQUE \\(game_id, id\\).*?UNIQUE \\(game_id, user_id\\).*?UNIQUE \\(game_id, guest_profile_id\\)/s",
    $sql,
    'players table matches the seats, owners, display names, recovery, and uniqueness contract',
);
checkHearthmerePattern(
    "/ALTER TABLE hearthmere_games.*?FOREIGN KEY \\(id, host_player_id\\).*?REFERENCES hearthmere_game_players\\(game_id, id\\).*?DEFERRABLE INITIALLY DEFERRED/s",
    $sql,
    'host foreign key is scoped to a seat in the same game',
);
checkHearthmerePattern(
    "/CREATE TABLE hearthmere_game_links \\(.*?id bigserial PRIMARY KEY.*?game_id bigint NOT NULL REFERENCES hearthmere_games\\(id\\) ON DELETE CASCADE.*?token_hash char\\(64\\) NOT NULL UNIQUE.*?expires_at timestamptz.*?created_at timestamptz NOT NULL DEFAULT now\\(\\)/s",
    $sql,
    'links table matches the invitation contract',
);
checkHearthmereSchema(1, preg_match_all('/^ALTER TABLE /m', $sql), 'migration alters only its new games table');
checkHearthmereSchema(4, preg_match_all('/^CREATE INDEX /m', $sql), 'migration creates exactly four indexes');
foreach ([
    'hearthmere_game_players_user_idx',
    'hearthmere_game_players_guest_idx',
    'hearthmere_game_links_game_idx',
    'hearthmere_games_status_updated_idx',
] as $index) {
    checkHearthmereSchema(true, str_contains($sql, "CREATE INDEX {$index}"), "migration creates {$index}");
}

$schema = (string) file_get_contents($postgres . '/SCHEMA.md');
$marker = strtok($schema, "\n");
checkHearthmereSchema("<!-- schema-version: {$currentVersion} -->", $marker, 'SCHEMA.md marker');
checkHearthmereSchema(true, str_contains($schema, "current release pin is **version {$currentVersion}**"), 'SCHEMA.md pin text');
checkHearthmereSchema(true, str_contains($schema, "## Current version {$currentVersion} inventory"), 'SCHEMA.md inventory heading');
checkHearthmereSchema(true, str_contains($schema, '| 36 | `036_hearthmere_games.sql` |'), 'SCHEMA.md migration history');
foreach (['hearthmere_games', 'hearthmere_game_players', 'hearthmere_game_links'] as $table) {
    checkHearthmereSchema(true, str_contains($schema, "`{$table}`"), "SCHEMA.md lists {$table}");
}
checkHearthmereSchema(true, str_contains($schema, '## Hearthmere game storage'), 'SCHEMA.md documents Hearthmere storage');

if ($failures !== []) {
    fwrite(STDERR, implode("\n", $failures) . "\n");
    exit(1);
}

fwrite(STDOUT, "Hearthmere schema regressions passed.\n");
