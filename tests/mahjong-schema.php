#!/usr/bin/env php
<?php

declare(strict_types=1);

use Wowie\Api\Database\SchemaVersionMinter;

require __DIR__ . '/../api/bootstrap.php';

$root = dirname(__DIR__);
$postgres = $root . '/docs/postgres';
$expectedVersion = 37;
$expectedHash = '7537e4cad36826f3e556473a0e667ab34ce891755e8af9c8ce85853311c76984';
$failures = [];

function checkMahjongSchema(mixed $expected, mixed $actual, string $message): void
{
    global $failures;
    if ($expected !== $actual) {
        $failures[] = "{$message}: expected " . var_export($expected, true) . ', got ' . var_export($actual, true);
    }
}

function checkMahjongPattern(string $pattern, string $sql, string $message): void
{
    checkMahjongSchema(1, preg_match($pattern, $sql), $message);
}

$chain = json_decode(
    (string) file_get_contents($postgres . '/migration-chain.json'),
    true,
    flags: JSON_THROW_ON_ERROR,
);
$versions = $chain['versions'] ?? [];
$tail = $versions[count($versions) - 1] ?? [];
$mahjongVersions = array_values(array_filter(
    $versions,
    static fn (array $version): bool => ($version['version'] ?? null) === $expectedVersion,
));
checkMahjongSchema(1, count($mahjongVersions), 'Mahjong schema version exists uniquely');
$mahjongVersion = $mahjongVersions[0] ?? [];
$update = $mahjongVersion['updates'][0] ?? [];

checkMahjongSchema(1, count($mahjongVersion['updates'] ?? []), 'Mahjong schema update count');
checkMahjongSchema('updates/037_mahjong_games.sql', $update['file'] ?? null, 'Mahjong schema update file');

$migrationPath = $postgres . '/updates/037_mahjong_games.sql';
$actualHash = hash_file('sha256', $migrationPath);
if ($actualHash !== $expectedHash) {
    $failures[] = "Mahjong migration hash mismatch: expected {$expectedHash}, actual hash_file('sha256') value {$actualHash}";
}
checkMahjongSchema($actualHash, $update['sha256'] ?? null, 'Mahjong chain checksum');

$currentVersion = $tail['version'] ?? null;
checkMahjongSchema($expectedVersion, $currentVersion, 'Mahjong migration is the chain tail');
checkMahjongSchema((string) $currentVersion, trim((string) file_get_contents($postgres . '/VERSION')), 'VERSION pin matches chain tail');
try {
    checkMahjongSchema($currentVersion, SchemaVersionMinter::validateDefinition($postgres)['targetVersion'], 'validated target version');
} catch (Throwable $error) {
    $failures[] = 'migration chain does not validate: ' . $error->getMessage();
}

$sql = (string) file_get_contents($migrationPath);
checkMahjongSchema(4, preg_match_all('/^CREATE TABLE /m', $sql), 'migration creates exactly four tables');
foreach (['mahjong_games', 'mahjong_game_players', 'mahjong_game_links', 'mahjong_game_moves'] as $table) {
    checkMahjongSchema(true, str_contains($sql, "CREATE TABLE {$table}"), "migration creates {$table}");
}
checkMahjongPattern(
    "/CREATE TABLE mahjong_games \\(.*?id bigserial PRIMARY KEY.*?public_id uuid NOT NULL UNIQUE DEFAULT gen_random_uuid\\(\\).*?CHECK \\(status IN \\('waiting', 'active', 'finished'\\)\\).*?state jsonb,.*?state_version integer NOT NULL DEFAULT 0 CHECK \\(state_version >= 0\\).*?winner_seat text CHECK \\(winner_seat IN \\('east', 'south', 'west', 'north'\\)\\).*?termination text,.*?created_at timestamptz NOT NULL DEFAULT now\\(\\).*?updated_at timestamptz NOT NULL DEFAULT now\\(\\).*?started_at timestamptz.*?finished_at timestamptz/s",
    $sql,
    'games table matches the lifecycle and state contract',
);
checkMahjongPattern(
    "/CREATE TABLE mahjong_game_players \\(.*?id bigserial PRIMARY KEY.*?game_id bigint NOT NULL REFERENCES mahjong_games\\(id\\) ON DELETE CASCADE.*?seat text NOT NULL CHECK \\(seat IN \\('east', 'south', 'west', 'north'\\)\\).*?user_id uuid REFERENCES users\\(id\\) ON DELETE SET NULL.*?guest_profile_id uuid REFERENCES chess_guest_profiles\\(id\\) ON DELETE SET NULL.*?display_name text NOT NULL DEFAULT ''.*?recovery_token_hash char\\(64\\) UNIQUE.*?created_at timestamptz NOT NULL DEFAULT now\\(\\).*?updated_at timestamptz NOT NULL DEFAULT now\\(\\).*?UNIQUE \\(game_id, seat\\)/s",
    $sql,
    'players table matches the seats, identities, recovery, and timestamp contract',
);
checkMahjongPattern(
    "/CREATE TABLE mahjong_game_links \\(.*?id bigserial PRIMARY KEY.*?game_id bigint NOT NULL REFERENCES mahjong_games\\(id\\) ON DELETE CASCADE.*?token_hash char\\(64\\) NOT NULL UNIQUE.*?purpose text NOT NULL CHECK \\(purpose = 'play'\\).*?created_by_player_id bigint REFERENCES mahjong_game_players\\(id\\) ON DELETE SET NULL.*?expires_at timestamptz.*?revoked_at timestamptz.*?created_at timestamptz NOT NULL DEFAULT now\\(\\)/s",
    $sql,
    'links table matches the play invitation contract',
);
checkMahjongPattern(
    "/CREATE TABLE mahjong_game_moves \\(.*?id bigserial PRIMARY KEY.*?game_id bigint NOT NULL REFERENCES mahjong_games\\(id\\) ON DELETE CASCADE.*?move_number integer NOT NULL.*?seat text NOT NULL CHECK \\(seat IN \\('east', 'south', 'west', 'north'\\)\\).*?action jsonb NOT NULL.*?created_at timestamptz NOT NULL DEFAULT now\\(\\).*?UNIQUE \\(game_id, move_number\\)/s",
    $sql,
    'moves table matches the ordered action contract',
);
checkMahjongSchema(4, preg_match_all('/^CREATE INDEX /m', $sql), 'migration creates exactly four indexes');
foreach ([
    'mahjong_game_players_user_idx',
    'mahjong_game_players_guest_idx',
    'mahjong_game_links_game_idx',
    'mahjong_games_status_updated_idx',
] as $index) {
    checkMahjongSchema(true, str_contains($sql, "CREATE INDEX {$index}"), "migration creates {$index}");
}

$schema = (string) file_get_contents($postgres . '/SCHEMA.md');
$marker = strtok($schema, "\n");
checkMahjongSchema("<!-- schema-version: {$currentVersion} -->", $marker, 'SCHEMA.md marker');
checkMahjongSchema(true, str_contains($schema, "current release pin is **version {$currentVersion}**"), 'SCHEMA.md pin text');
checkMahjongSchema(true, str_contains($schema, "## Current version {$currentVersion} inventory"), 'SCHEMA.md inventory heading');
checkMahjongSchema(true, str_contains($schema, '| 37 | `037_mahjong_games.sql` |'), 'SCHEMA.md migration history');
foreach (['mahjong_games', 'mahjong_game_players', 'mahjong_game_links', 'mahjong_game_moves'] as $table) {
    checkMahjongSchema(true, str_contains($schema, "`{$table}`"), "SCHEMA.md lists {$table}");
}
checkMahjongSchema(true, str_contains($schema, '## Mahjong game storage'), 'SCHEMA.md documents Mahjong storage');

if ($failures !== []) {
    fwrite(STDERR, implode("\n", $failures) . "\n");
    exit(1);
}

fwrite(STDOUT, "Mahjong schema regressions passed.\n");
