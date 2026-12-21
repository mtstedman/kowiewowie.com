#!/usr/bin/env php
<?php

declare(strict_types=1);

$root = dirname(__DIR__);
$postgres = $root . '/docs/postgres';
$expectedHash = '47590c7ef4e12eb4e59ef40dd88b1a7d236c088901fadb33248cd2a09b79767e';
$failures = [];

function checkCheckersSchema(mixed $expected, mixed $actual, string $message): void
{
    global $failures;
    if ($expected !== $actual) {
        $failures[] = "{$message}: expected " . var_export($expected, true) . ', got ' . var_export($actual, true);
    }
}

$chain = json_decode(
    (string) file_get_contents($postgres . '/migration-chain.json'),
    true,
    flags: JSON_THROW_ON_ERROR,
);
$versions = $chain['versions'] ?? [];
$tail = $versions[count($versions) - 1] ?? [];
$checkersVersions = array_values(array_filter(
    $versions,
    static fn (array $version): bool => ($version['version'] ?? null) === 31,
));
checkCheckersSchema(1, count($checkersVersions), 'version 31 exists uniquely');
$checkersVersion = $checkersVersions[0] ?? [];
$update = $checkersVersion['updates'][0] ?? [];

checkCheckersSchema(1, count($checkersVersion['updates'] ?? []), 'version 31 update count');
checkCheckersSchema('updates/031_checkers_games.sql', $update['file'] ?? null, 'version 31 update file');

$migrationPath = $postgres . '/updates/031_checkers_games.sql';
$actualHash = hash_file('sha256', $migrationPath);
if ($actualHash !== $expectedHash) {
    $failures[] = "checkers migration hash mismatch: expected {$expectedHash}, actual hash_file('sha256') value {$actualHash}";
}
checkCheckersSchema($actualHash, $update['sha256'] ?? null, 'version 31 chain checksum');

$currentVersion = $tail['version'] ?? null;
checkCheckersSchema(true, is_int($currentVersion) && $currentVersion >= 31, 'chain includes version 31 or later');
$version = trim((string) file_get_contents($postgres . '/VERSION'));
checkCheckersSchema((string) $currentVersion, $version, 'VERSION pin matches chain tail');

$schema = (string) file_get_contents($postgres . '/SCHEMA.md');
$marker = strtok($schema, "\n");
checkCheckersSchema("<!-- schema-version: {$currentVersion} -->", $marker, 'SCHEMA.md marker');
checkCheckersSchema(true, str_contains($schema, "## Current version {$currentVersion} inventory"), 'SCHEMA.md inventory heading');
foreach (['checkers_games', 'checkers_game_players', 'checkers_game_links', 'checkers_game_moves'] as $table) {
    checkCheckersSchema(true, str_contains($schema, "`{$table}`"), "SCHEMA.md lists {$table}");
}

if ($failures !== []) {
    fwrite(STDERR, implode("\n", $failures) . "\n");
    exit(1);
}

fwrite(STDOUT, "Checkers schema regressions passed.\n");
