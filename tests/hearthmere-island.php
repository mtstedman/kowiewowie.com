#!/usr/bin/env php
<?php

declare(strict_types=1);

use Wowie\Api\Hearthmere\Good;
use Wowie\Api\Hearthmere\HearthmereRuleException;
use Wowie\Api\Hearthmere\Island;
use Wowie\Api\Hearthmere\Randomizer;
use Wowie\Api\Hearthmere\SecureRandomizer;
use Wowie\Api\Hearthmere\Terrain;

require_once __DIR__ . '/../api/bootstrap.php';

function hearthmereAssert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function hearthmereSame(mixed $expected, mixed $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new RuntimeException($message . ' (expected ' . var_export($expected, true) . ', got ' . var_export($actual, true) . ')');
    }
}

function hearthmereCounts(array $values): array
{
    $counts = array_count_values($values);
    ksort($counts);
    return $counts;
}

function hearthmereJsonbOrder(mixed $value): mixed
{
    if (!is_array($value)) {
        return $value;
    }
    if (array_is_list($value)) {
        return array_map('hearthmereJsonbOrder', $value);
    }
    uksort($value, static fn (string $a, string $b): int => strlen($a) <=> strlen($b) ?: strcmp($a, $b));
    return array_map('hearthmereJsonbOrder', $value);
}

$identity = new class implements Randomizer {
    public function shuffle(array $items): array
    {
        return array_values($items);
    }

    public function rollDie(): int
    {
        return 1;
    }

    public function pick(int $count): int
    {
        return 0;
    }
};

hearthmereSame(['birch', 'peat', 'salt', 'barley', 'copper'], array_map(static fn (Good $good): string => $good->value, Good::cases()), 'goods have the original Hearthmere keys');
hearthmereSame(['birch', 'peat', 'salt', 'barley', 'copper', 'mere'], array_map(static fn (Terrain $terrain): string => $terrain->value, Terrain::cases()), 'terrains include the five goods and the mere');
hearthmereSame(null, Terrain::Mere->good(), 'the mere does not yield a good');
hearthmereSame(Good::Copper, Terrain::Copper->good(), 'yielding terrain identifies its good');
hearthmereAssert(class_exists(Wowie\Api\Clue\ClueRuleException::class), 'existing autoload prefixes still resolve');

$island = Island::generate($identity);
$data = $island->toArray();
hearthmereSame(22, count($data['hexes']), 'island has 22 hexes');
hearthmereSame(62, count($data['vertices']), 'island has 62 shared vertices');
hearthmereSame(83, count($data['edges']), 'island has 83 shared edges');
hearthmereSame(8, count($data['docks']), 'island has eight docks');

hearthmereSame(
    ['barley' => 5, 'birch' => 5, 'copper' => 3, 'mere' => 1, 'peat' => 4, 'salt' => 4],
    hearthmereCounts(array_column($data['hexes'], 'terrain')),
    'terrain counts match the Hearthmere island',
);
$numbers = array_values(array_filter(array_column($data['hexes'], 'number'), static fn (?int $number): bool => $number !== null));
hearthmereSame([2 => 1, 3 => 2, 4 => 3, 5 => 2, 6 => 2, 8 => 2, 9 => 2, 10 => 3, 11 => 2, 12 => 2], hearthmereCounts($numbers), 'number token counts match');
foreach ($data['hexes'] as $hex) {
    hearthmereSame($hex['terrain'] === 'mere', $hex['number'] === null, 'only the mere lacks a number');
    if ($hex['number'] === 6 || $hex['number'] === 8) {
        $adjacentHexes = [];
        foreach ($island->hexVertices($hex['id']) as $vertexId) {
            array_push($adjacentHexes, ...$island->vertexHexes($vertexId));
        }
        foreach (array_unique($adjacentHexes) as $adjacentId) {
            if ($adjacentId !== $hex['id'] && count(array_intersect($island->hexVertices($hex['id']), $island->hexVertices($adjacentId))) === 2) {
                hearthmereAssert(!in_array($data['hexes'][$adjacentId]['number'], [6, 8], true), '6 and 8 tokens are never adjacent');
            }
        }
    }
}

$edgeUse = array_fill(0, count($data['edges']), 0);
foreach ($data['hexes'] as $hex) {
    $vertices = $island->hexVertices($hex['id']);
    for ($side = 0; $side < 6; $side++) {
        $pair = [$vertices[$side], $vertices[($side + 1) % 6]];
        sort($pair);
        foreach ($data['edges'] as $edge) {
            if ([$edge['a'], $edge['b']] === $pair) {
                $edgeUse[$edge['id']]++;
                break;
            }
        }
    }
}
hearthmereSame(34, count(array_filter($edgeUse, static fn (int $uses): bool => $uses === 1)), 'island has 34 coastal edges');
$usedDockVertices = [];
$dockGoods = [];
foreach ($data['docks'] as $dock) {
    hearthmereSame(1, $edgeUse[$dock['edge']], 'each dock lies on a coastal edge');
    [$a, $b] = $island->edgeVertices($dock['edge']);
    hearthmereAssert(!isset($usedDockVertices[$a]) && !isset($usedDockVertices[$b]), 'docks do not share vertices');
    $usedDockVertices[$a] = $usedDockVertices[$b] = true;
    hearthmereSame($dock, $island->vertexDock($a), 'dock is found from either endpoint');
    hearthmereSame($dock, $island->vertexDock($b), 'dock is found from either endpoint');
    $dockGoods[] = $dock['good'];
    hearthmereSame($dock['good'] === null ? 3 : 2, $dock['rate'], 'dock rate matches its kind');
}
usort($dockGoods, static fn (?string $a, ?string $b): int => ($a ?? '') <=> ($b ?? ''));
hearthmereSame([null, null, null, 'barley', 'birch', 'copper', 'peat', 'salt'], $dockGoods, 'there is one specialist dock per good and three general docks');

foreach ($data['vertices'] as $vertex) {
    foreach ($island->vertexEdges($vertex['id']) as $edgeId) {
        hearthmereAssert(in_array($vertex['id'], $island->edgeVertices($edgeId), true), 'vertex edge lookup is reciprocal');
    }
    foreach ($island->vertexNeighbours($vertex['id']) as $neighbourId) {
        hearthmereAssert(in_array($vertex['id'], $island->vertexNeighbours($neighbourId), true), 'vertex neighbour lookup is reciprocal');
    }
}

hearthmereSame($data, Island::fromArray($data)->toArray(), 'stored islands round-trip exactly');
hearthmereSame($data, Island::fromArray(hearthmereJsonbOrder($data))->toArray(), 'stored islands survive database object-key reordering');
$bad = $data;
$bad['hexes'][0]['terrain'] = 'mere';
try {
    Island::fromArray($bad);
    throw new RuntimeException('malformed terrain data should be rejected');
} catch (HearthmereRuleException $error) {
    hearthmereSame('invalid_island', $error->ruleCode, 'malformed stored islands have a stable rule code');
}
$bad = $data;
$bad['docks'][1]['edge'] = $bad['docks'][0]['edge'];
try {
    Island::fromArray($bad);
    throw new RuntimeException('overlapping docks should be rejected');
} catch (HearthmereRuleException) {
}

$secure = new SecureRandomizer();
hearthmereSame(22, count(Island::generate($secure)->toArray()['hexes']), 'secure random generation produces a complete island');
$items = range(1, 12);
$shuffled = $secure->shuffle($items);
sort($shuffled);
hearthmereSame($items, $shuffled, 'secure shuffle preserves items');
hearthmereAssert($secure->rollDie() >= 1 && $secure->rollDie() <= 6, 'secure die rolls are in range');
hearthmereAssert($secure->pick(5) >= 0 && $secure->pick(5) < 5, 'secure picks are in range');

$ruleError = new HearthmereRuleException('illegal_build', 'That build is not legal.');
hearthmereSame('illegal_build', $ruleError->ruleCode(), 'rule exceptions expose their stable code');

echo "Hearthmere island tests passed.\n";
