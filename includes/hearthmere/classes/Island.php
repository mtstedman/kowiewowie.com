<?php

declare(strict_types=1);

namespace Wowie\Api\Hearthmere;

final class Island
{
    private const ROW_LENGTHS = [4, 5, 4, 5, 4];
    private const TERRAIN_COUNTS = [
        'birch' => 5,
        'barley' => 5,
        'peat' => 4,
        'salt' => 4,
        'copper' => 3,
        'mere' => 1,
    ];
    private const NUMBER_COUNTS = [2 => 1, 3 => 2, 4 => 3, 5 => 2, 6 => 2, 8 => 2, 9 => 2, 10 => 3, 11 => 2, 12 => 2];

    /** @param list<array{id:int,q:int,r:int,terrain:string,number:?int}> $hexes
     *  @param list<array{id:int,x:float,y:float}> $vertices
     *  @param list<array{id:int,a:int,b:int}> $edges
     *  @param list<array{id:int,edge:int,good:?string,rate:int}> $docks
     *  @param array<int,list<int>> $hexVertices
     *  @param array<int,list<int>> $vertexHexes
     *  @param array<int,list<int>> $vertexEdges
     *  @param array<int,list<int>> $vertexNeighbours
     */
    private function __construct(
        private readonly array $hexes,
        private readonly array $vertices,
        private readonly array $edges,
        private readonly array $docks,
        private readonly array $hexVertices,
        private readonly array $vertexHexes,
        private readonly array $vertexEdges,
        private readonly array $vertexNeighbours,
    ) {
    }

    public static function generate(Randomizer $randomizer): self
    {
        $geometry = self::geometry();
        $terrains = [];
        foreach (self::TERRAIN_COUNTS as $terrain => $count) {
            array_push($terrains, ...array_fill(0, $count, $terrain));
        }
        $terrains = array_values($randomizer->shuffle($terrains));
        if (count($terrains) !== 22 || !self::sameCounts(self::TERRAIN_COUNTS, array_count_values($terrains))) {
            throw new HearthmereRuleException('invalid_randomizer', 'The randomizer returned an invalid terrain shuffle.');
        }

        $landIds = [];
        foreach ($terrains as $hexId => $terrain) {
            if ($terrain !== Terrain::Mere->value) {
                $landIds[] = $hexId;
            }
        }
        $numbers = self::placeNumbers($landIds, $geometry['hexNeighbours'], $randomizer);

        $hexes = [];
        foreach ($geometry['hexes'] as $hex) {
            $id = $hex['id'];
            $hexes[] = $hex + ['terrain' => $terrains[$id], 'number' => $numbers[$id] ?? null];
        }

        $coastalCycle = self::coastalCycle($geometry['edges'], $geometry['edgeHexes']);
        $offset = $randomizer->pick(count($coastalCycle));
        if ($offset < 0 || $offset >= count($coastalCycle)) {
            throw new HearthmereRuleException('invalid_randomizer', 'The randomizer returned an invalid choice.');
        }
        $dockKinds = [
            Good::Birch->value, Good::Peat->value, Good::Salt->value,
            Good::Barley->value, Good::Copper->value, null, null, null,
        ];
        $dockKinds = array_values($randomizer->shuffle($dockKinds));
        $expectedKinds = $dockKinds;
        usort($expectedKinds, static fn (?string $a, ?string $b): int => ($a ?? '') <=> ($b ?? ''));
        $validKinds = [null, null, null, 'barley', 'birch', 'copper', 'peat', 'salt'];
        if ($expectedKinds !== $validKinds) {
            throw new HearthmereRuleException('invalid_randomizer', 'The randomizer returned an invalid dock shuffle.');
        }

        $docks = [];
        for ($index = 0; $index < 8; $index++) {
            $cycleIndex = ($offset + intdiv($index * count($coastalCycle), 8)) % count($coastalCycle);
            $good = $dockKinds[$index];
            $docks[] = ['id' => $index, 'edge' => $coastalCycle[$cycleIndex], 'good' => $good, 'rate' => $good === null ? 3 : 2];
        }

        return new self(
            $hexes,
            $geometry['vertices'],
            $geometry['edges'],
            $docks,
            $geometry['hexVertices'],
            $geometry['vertexHexes'],
            $geometry['vertexEdges'],
            $geometry['vertexNeighbours'],
        );
    }

    public static function fromArray(array $data): self
    {
        self::assertKeys($data, ['hexes', 'vertices', 'edges', 'docks'], 'island');
        foreach (['hexes', 'vertices', 'edges', 'docks'] as $key) {
            if (!is_array($data[$key]) || !array_is_list($data[$key])) {
                self::invalid('The island ' . $key . ' must be a list.');
            }
        }

        $geometry = self::geometry();
        if (count($data['hexes']) !== 22 || count($data['vertices']) !== 62 || count($data['edges']) !== 83 || count($data['docks']) !== 8) {
            self::invalid('The island has invalid component counts.');
        }

        $hexes = [];
        $terrainCounts = [];
        $numberCounts = [];
        $highHexes = [];
        foreach ($data['hexes'] as $index => $hex) {
            if (!is_array($hex)) {
                self::invalid('Each hex must be an object.');
            }
            self::assertKeys($hex, ['id', 'q', 'r', 'terrain', 'number'], 'hex');
            $expected = $geometry['hexes'][$index];
            if (!is_int($hex['id']) || !is_int($hex['q']) || !is_int($hex['r']) || $hex['id'] !== $index
                || $hex['q'] !== $expected['q'] || $hex['r'] !== $expected['r'] || !is_string($hex['terrain'])
                || Terrain::tryFrom($hex['terrain']) === null || (!is_int($hex['number']) && $hex['number'] !== null)) {
                self::invalid('A hex is malformed.');
            }
            if (($hex['terrain'] === Terrain::Mere->value) !== ($hex['number'] === null)) {
                self::invalid('Only the mere may lack a number.');
            }
            if ($hex['number'] !== null && !isset(self::NUMBER_COUNTS[$hex['number']])) {
                self::invalid('A hex has an invalid number token.');
            }
            $terrainCounts[$hex['terrain']] = ($terrainCounts[$hex['terrain']] ?? 0) + 1;
            if ($hex['number'] !== null) {
                $numberCounts[$hex['number']] = ($numberCounts[$hex['number']] ?? 0) + 1;
                if ($hex['number'] === 6 || $hex['number'] === 8) {
                    $highHexes[$index] = true;
                }
            }
            $hexes[] = ['id' => $index, 'q' => $hex['q'], 'r' => $hex['r'], 'terrain' => $hex['terrain'], 'number' => $hex['number']];
        }
        if (!self::sameCounts(self::TERRAIN_COUNTS, $terrainCounts) || !self::sameCounts(self::NUMBER_COUNTS, $numberCounts)) {
            self::invalid('Terrain or number token counts are invalid.');
        }
        foreach (array_keys($highHexes) as $hexId) {
            foreach ($geometry['hexNeighbours'][$hexId] as $neighbour) {
                if (isset($highHexes[$neighbour])) {
                    self::invalid('Number tokens 6 and 8 may not be adjacent.');
                }
            }
        }

        foreach ($data['vertices'] as $index => $vertex) {
            if (!is_array($vertex)) {
                self::invalid('Each vertex must be an object.');
            }
            self::assertKeys($vertex, ['id', 'x', 'y'], 'vertex');
            $expected = $geometry['vertices'][$index];
            if (!is_int($vertex['id']) || $vertex['id'] !== $index || (!is_int($vertex['x']) && !is_float($vertex['x']))
                || (!is_int($vertex['y']) && !is_float($vertex['y'])) || abs((float) $vertex['x'] - $expected['x']) > 1.0e-10
                || abs((float) $vertex['y'] - $expected['y']) > 1.0e-10) {
                self::invalid('A vertex is malformed.');
            }
        }
        foreach ($data['edges'] as $index => $edge) {
            if (!is_array($edge)) {
                self::invalid('Each edge must be an object.');
            }
            self::assertKeys($edge, ['id', 'a', 'b'], 'edge');
            $expected = $geometry['edges'][$index];
            if (!is_int($edge['id']) || !is_int($edge['a']) || !is_int($edge['b'])
                || $edge['id'] !== $expected['id'] || $edge['a'] !== $expected['a'] || $edge['b'] !== $expected['b']) {
                self::invalid('An edge is malformed.');
            }
        }

        $coastal = [];
        foreach ($geometry['edgeHexes'] as $edgeId => $hexIds) {
            if (count($hexIds) === 1) {
                $coastal[$edgeId] = true;
            }
        }
        $docks = [];
        $usedEdges = [];
        $usedVertices = [];
        $dockGoods = [];
        foreach ($data['docks'] as $index => $dock) {
            if (!is_array($dock)) {
                self::invalid('Each dock must be an object.');
            }
            self::assertKeys($dock, ['id', 'edge', 'good', 'rate'], 'dock');
            if (!is_int($dock['id']) || $dock['id'] !== $index || !is_int($dock['edge']) || !isset($coastal[$dock['edge']])
                || (!is_string($dock['good']) && $dock['good'] !== null) || !is_int($dock['rate'])
                || ($dock['good'] === null ? $dock['rate'] !== 3 : ($dock['rate'] !== 2 || Good::tryFrom($dock['good']) === null))
                || isset($usedEdges[$dock['edge']])) {
                self::invalid('A dock is malformed.');
            }
            $edge = $geometry['edges'][$dock['edge']];
            if (isset($usedVertices[$edge['a']]) || isset($usedVertices[$edge['b']])) {
                self::invalid('Docks may not share a vertex.');
            }
            $usedEdges[$dock['edge']] = true;
            $usedVertices[$edge['a']] = $usedVertices[$edge['b']] = true;
            $dockGoods[] = $dock['good'];
            $docks[] = ['id' => $dock['id'], 'edge' => $dock['edge'], 'good' => $dock['good'], 'rate' => $dock['rate']];
        }
        usort($dockGoods, static fn (?string $a, ?string $b): int => ($a ?? '') <=> ($b ?? ''));
        if ($dockGoods !== [null, null, null, 'barley', 'birch', 'copper', 'peat', 'salt']) {
            self::invalid('Dock types are invalid.');
        }

        return new self($hexes, $geometry['vertices'], $geometry['edges'], $docks, $geometry['hexVertices'], $geometry['vertexHexes'], $geometry['vertexEdges'], $geometry['vertexNeighbours']);
    }

    /** @return array{hexes:list<array{id:int,q:int,r:int,terrain:string,number:?int}>,vertices:list<array{id:int,x:float,y:float}>,edges:list<array{id:int,a:int,b:int}>,docks:list<array{id:int,edge:int,good:?string,rate:int}>} */
    public function toArray(): array
    {
        return ['hexes' => $this->hexes, 'vertices' => $this->vertices, 'edges' => $this->edges, 'docks' => $this->docks];
    }

    /** @return list<int> */
    public function hexVertices(int $hexId): array
    {
        return $this->lookup($this->hexVertices, $hexId, 'unknown_hex');
    }

    /** @return list<int> */
    public function vertexHexes(int $vertexId): array
    {
        return $this->lookup($this->vertexHexes, $vertexId, 'unknown_vertex');
    }

    /** @return list<int> */
    public function vertexEdges(int $vertexId): array
    {
        return $this->lookup($this->vertexEdges, $vertexId, 'unknown_vertex');
    }

    /** @return list<int> */
    public function vertexNeighbours(int $vertexId): array
    {
        return $this->lookup($this->vertexNeighbours, $vertexId, 'unknown_vertex');
    }

    /** @return array{0:int,1:int} */
    public function edgeVertices(int $edgeId): array
    {
        if (!isset($this->edges[$edgeId])) {
            throw new HearthmereRuleException('unknown_edge', 'Unknown island edge.');
        }
        return [$this->edges[$edgeId]['a'], $this->edges[$edgeId]['b']];
    }

    /** @return array{id:int,edge:int,good:?string,rate:int}|null */
    public function vertexDock(int $vertexId): ?array
    {
        if (!isset($this->vertices[$vertexId])) {
            throw new HearthmereRuleException('unknown_vertex', 'Unknown island vertex.');
        }
        foreach ($this->docks as $dock) {
            $edge = $this->edges[$dock['edge']];
            if ($edge['a'] === $vertexId || $edge['b'] === $vertexId) {
                return $dock;
            }
        }
        return null;
    }

    /** @param array<int,list<int>> $lookup @return list<int> */
    private function lookup(array $lookup, int $id, string $code): array
    {
        if (!isset($lookup[$id])) {
            throw new HearthmereRuleException($code, 'Unknown island component.');
        }
        return $lookup[$id];
    }

    /** @return array<int,int> */
    private static function placeNumbers(array $landIds, array $neighbours, Randomizer $randomizer): array
    {
        $tokens = [];
        foreach (self::NUMBER_COUNTS as $number => $count) {
            array_push($tokens, ...array_fill(0, $count, $number));
        }
        for ($attempt = 0; $attempt < 32; $attempt++) {
            $candidate = array_values($randomizer->shuffle($tokens));
            if (count($candidate) !== 21 || !self::sameCounts(self::NUMBER_COUNTS, array_count_values($candidate))) {
                throw new HearthmereRuleException('invalid_randomizer', 'The randomizer returned an invalid number shuffle.');
            }
            $placed = array_combine($landIds, $candidate);
            if (self::numbersAreValid($placed, $neighbours)) {
                return $placed;
            }
        }

        $highIds = self::independentHexes($landIds, $neighbours, 4);
        if (count($highIds) !== 4) {
            throw new HearthmereRuleException('island_generation_failed', 'Could not place the island number tokens.');
        }
        $placed = [];
        foreach ($highIds as $index => $hexId) {
            $placed[$hexId] = $index < 2 ? 6 : 8;
        }
        $ordinary = array_values(array_filter($tokens, static fn (int $number): bool => $number !== 6 && $number !== 8));
        $ordinaryIndex = 0;
        foreach ($landIds as $hexId) {
            if (!isset($placed[$hexId])) {
                $placed[$hexId] = $ordinary[$ordinaryIndex++];
            }
        }
        return $placed;
    }

    private static function numbersAreValid(array $placed, array $neighbours): bool
    {
        foreach ($placed as $hexId => $number) {
            if ($number !== 6 && $number !== 8) {
                continue;
            }
            foreach ($neighbours[$hexId] as $neighbour) {
                if (($placed[$neighbour] ?? null) === 6 || ($placed[$neighbour] ?? null) === 8) {
                    return false;
                }
            }
        }
        return true;
    }

    /** @return list<int> */
    private static function independentHexes(array $candidates, array $neighbours, int $needed, array $chosen = []): array
    {
        if (count($chosen) === $needed) {
            return $chosen;
        }
        while ($candidates !== []) {
            $candidate = array_shift($candidates);
            $remaining = array_values(array_filter($candidates, static fn (int $id): bool => !in_array($id, $neighbours[$candidate], true)));
            $result = self::independentHexes($remaining, $neighbours, $needed, [...$chosen, $candidate]);
            if (count($result) === $needed) {
                return $result;
            }
        }
        return [];
    }

    /** @return array<string,mixed> */
    private static function geometry(): array
    {
        $hexes = [];
        $vertices = [];
        $vertexIds = [];
        $hexVertices = [];
        $vertexHexes = [];
        $vertexEdges = [];
        $vertexNeighbours = [];
        $edges = [];
        $edgeIds = [];
        $edgeHexes = [];
        $offsets = [[1, 1], [0, 2], [-1, 1], [-1, -1], [0, -2], [1, -1]];

        foreach (self::ROW_LENGTHS as $row => $length) {
            for ($column = 0; $column < $length; $column++) {
                $hexId = count($hexes);
                $hexes[] = ['id' => $hexId, 'q' => $column, 'r' => $row];
                $centerX = (2 * $column) + ($length === 4 ? 1 : 0);
                $centerY = 3 * $row;
                $corners = [];
                foreach ($offsets as [$dx, $dy]) {
                    $xUnit = $centerX + $dx;
                    $yUnit = $centerY + $dy;
                    $key = $xUnit . ':' . $yUnit;
                    if (!isset($vertexIds[$key])) {
                        $vertexId = count($vertices);
                        $vertexIds[$key] = $vertexId;
                        $vertices[] = ['id' => $vertexId, 'x' => $xUnit * sqrt(3) / 2, 'y' => $yUnit / 2];
                        $vertexHexes[$vertexId] = [];
                        $vertexEdges[$vertexId] = [];
                        $vertexNeighbours[$vertexId] = [];
                    }
                    $vertexId = $vertexIds[$key];
                    $corners[] = $vertexId;
                    $vertexHexes[$vertexId][] = $hexId;
                }
                $hexVertices[$hexId] = $corners;
                for ($side = 0; $side < 6; $side++) {
                    $a = $corners[$side];
                    $b = $corners[($side + 1) % 6];
                    $key = min($a, $b) . ':' . max($a, $b);
                    if (!isset($edgeIds[$key])) {
                        $edgeId = count($edges);
                        $edgeIds[$key] = $edgeId;
                        $edges[] = ['id' => $edgeId, 'a' => min($a, $b), 'b' => max($a, $b)];
                        $edgeHexes[$edgeId] = [];
                        $vertexEdges[$a][] = $edgeId;
                        $vertexEdges[$b][] = $edgeId;
                        $vertexNeighbours[$a][] = $b;
                        $vertexNeighbours[$b][] = $a;
                    }
                    $edgeHexes[$edgeIds[$key]][] = $hexId;
                }
            }
        }

        $hexNeighbours = array_fill(0, count($hexes), []);
        foreach ($edgeHexes as $hexIds) {
            if (count($hexIds) === 2) {
                [$a, $b] = $hexIds;
                $hexNeighbours[$a][] = $b;
                $hexNeighbours[$b][] = $a;
            }
        }
        foreach ($vertexHexes as &$ids) { sort($ids); }
        unset($ids);
        foreach ($vertexEdges as &$ids) { sort($ids); }
        unset($ids);
        foreach ($vertexNeighbours as &$ids) { sort($ids); }
        unset($ids);
        foreach ($hexNeighbours as &$ids) { sort($ids); }
        unset($ids);

        return compact('hexes', 'vertices', 'edges', 'hexVertices', 'vertexHexes', 'vertexEdges', 'vertexNeighbours', 'edgeHexes', 'hexNeighbours');
    }

    /** @return list<int> */
    private static function coastalCycle(array $edges, array $edgeHexes): array
    {
        $byVertex = [];
        $edgeByPair = [];
        foreach ($edgeHexes as $edgeId => $hexIds) {
            if (count($hexIds) !== 1) {
                continue;
            }
            $edge = $edges[$edgeId];
            $byVertex[$edge['a']][] = $edge['b'];
            $byVertex[$edge['b']][] = $edge['a'];
            $edgeByPair[min($edge['a'], $edge['b']) . ':' . max($edge['a'], $edge['b'])] = $edgeId;
        }
        $start = min(array_keys($byVertex));
        sort($byVertex[$start]);
        $previous = $start;
        $current = $byVertex[$start][0];
        $cycle = [$edgeByPair[min($start, $current) . ':' . max($start, $current)]];
        while ($current !== $start) {
            $nextCandidates = $byVertex[$current];
            $next = $nextCandidates[0] === $previous ? $nextCandidates[1] : $nextCandidates[0];
            $cycle[] = $edgeByPair[min($current, $next) . ':' . max($current, $next)];
            $previous = $current;
            $current = $next;
        }
        return $cycle;
    }

    private static function assertKeys(array $value, array $keys, string $subject): void
    {
        $actual = array_keys($value);
        sort($actual);
        sort($keys);
        if ($actual !== $keys) {
            self::invalid('The ' . $subject . ' fields are invalid.');
        }
    }

    private static function sameCounts(array $expected, array $actual): bool
    {
        ksort($expected);
        ksort($actual);
        return $expected === $actual;
    }

    private static function invalid(string $message): never
    {
        throw new HearthmereRuleException('invalid_island', $message);
    }
}
