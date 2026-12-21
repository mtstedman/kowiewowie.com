<?php

declare(strict_types=1);

namespace Wowie\Api\Hearthmere;

final class TrailNetwork
{
    /**
     * @param list<array{edge:int,seat:int}> $trails
     * @param list<array{vertex:int,seat:int,kind:string}> $buildings
     * @return list<int>
     */
    public static function legalEdges(Island $island, int $seat, array $trails, array $buildings): array
    {
        $occupied = array_fill_keys(array_column($trails, 'edge'), true);
        $ownEdgesAt = [];
        foreach ($trails as $trail) {
            if ($trail['seat'] !== $seat) {
                continue;
            }
            foreach ($island->edgeVertices($trail['edge']) as $vertex) {
                $ownEdgesAt[$vertex] = true;
            }
        }
        $ownBuildings = [];
        $blocked = [];
        foreach ($buildings as $building) {
            if ($building['seat'] === $seat) {
                $ownBuildings[$building['vertex']] = true;
            } else {
                $blocked[$building['vertex']] = true;
            }
        }

        $legal = [];
        foreach ($island->toArray()['edges'] as $edge) {
            if (isset($occupied[$edge['id']])) {
                continue;
            }
            foreach ([$edge['a'], $edge['b']] as $vertex) {
                if (isset($ownBuildings[$vertex]) || (isset($ownEdgesAt[$vertex]) && !isset($blocked[$vertex]))) {
                    $legal[] = $edge['id'];
                    break;
                }
            }
        }
        return $legal;
    }

    /**
     * Longest edge-simple trail. An opponent building may be an endpoint, but a
     * route that arrives there cannot continue through it.
     *
     * @param list<array{edge:int,seat:int}> $trails
     * @param list<array{vertex:int,seat:int,kind:string}> $buildings
     */
    public static function longest(Island $island, int $seat, array $trails, array $buildings): int
    {
        $byVertex = [];
        foreach ($trails as $trail) {
            if ($trail['seat'] !== $seat) {
                continue;
            }
            [$a, $b] = $island->edgeVertices($trail['edge']);
            $byVertex[$a][] = [$trail['edge'], $b];
            $byVertex[$b][] = [$trail['edge'], $a];
        }
        if ($byVertex === []) {
            return 0;
        }
        $blocked = [];
        foreach ($buildings as $building) {
            if ($building['seat'] !== $seat) {
                $blocked[$building['vertex']] = true;
            }
        }

        $best = 0;
        foreach (array_keys($byVertex) as $start) {
            $best = max($best, self::walk((int) $start, $byVertex, $blocked, [], false));
        }
        return $best;
    }

    /** @param array<int,list<array{0:int,1:int}>> $byVertex @param array<int,bool> $blocked @param array<int,bool> $used */
    private static function walk(int $vertex, array $byVertex, array $blocked, array $used, bool $arrived): int
    {
        if ($arrived && isset($blocked[$vertex])) {
            return 0;
        }
        $best = 0;
        foreach ($byVertex[$vertex] ?? [] as [$edge, $next]) {
            if (isset($used[$edge])) {
                continue;
            }
            $nextUsed = $used;
            $nextUsed[$edge] = true;
            $best = max($best, 1 + self::walk($next, $byVertex, $blocked, $nextUsed, true));
        }
        return $best;
    }
}
