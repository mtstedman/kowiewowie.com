#!/usr/bin/env php
<?php

declare(strict_types=1);

use Wowie\Api\Hearthmere\HearthmereGame;
use Wowie\Api\Hearthmere\HearthmereRuleException;
use Wowie\Api\Hearthmere\Randomizer;
use Wowie\Api\Hearthmere\TrailNetwork;

require_once __DIR__ . '/../api/bootstrap.php';

final class ScriptedHearthmereRandomizer implements Randomizer
{
    /** @param list<int> $dice @param list<int> $picks */
    public function __construct(private array $dice = [], private array $picks = [])
    {
    }

    public function shuffle(array $items): array
    {
        return array_values($items);
    }

    public function rollDie(): int
    {
        return array_shift($this->dice) ?? 1;
    }

    public function pick(int $count): int
    {
        return array_shift($this->picks) ?? 0;
    }
}

function hmSame(mixed $expected, mixed $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new RuntimeException($message . ' (expected ' . var_export($expected, true) . ', got ' . var_export($actual, true) . ')');
    }
}

function hmTrue(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

/** @param callable():void $action */
function hmRule(callable $action, string $code, string $message): void
{
    try {
        $action();
    } catch (HearthmereRuleException $error) {
        hmSame($code, $error->ruleCode, $message . ' [rule code]');
        return;
    }
    throw new RuntimeException($message . ' [no exception]');
}

/** @return array<string,int> */
function hmGoods(int $birch = 0, int $peat = 0, int $salt = 0, int $barley = 0, int $copper = 0): array
{
    return compact('birch', 'peat', 'salt', 'barley', 'copper');
}

function hmRestore(array $state, ?ScriptedHearthmereRandomizer $random = null): HearthmereGame
{
    return HearthmereGame::fromState($state, $random ?? new ScriptedHearthmereRandomizer());
}

function hmSetup(int $seats = 2, ?ScriptedHearthmereRandomizer $random = null): HearthmereGame
{
    $game = HearthmereGame::start($seats, $random ?? new ScriptedHearthmereRandomizer());
    while ($game->viewFor(null)['phase'] === 'setup') {
        $view = $game->viewFor($game->viewFor(null)['turn_seat']);
        $choice = $view['options']['setup'][0];
        $game->act($view['turn_seat'], 'setup_place', ['vertex' => $choice['vertex'], 'edge' => $choice['edges'][0]]);
    }
    return $game;
}

function hmFund(HearthmereGame $game, array $hands): HearthmereGame
{
    $state = $game->toState();
    foreach ($hands as $seat => $goods) {
        foreach ($goods as $good => $count) {
            $state['players'][$seat]['goods'][$good] += $count;
            $state['bank'][$good] -= $count;
        }
    }
    return hmRestore($state);
}

function hmConserved(HearthmereGame $game, string $message): void
{
    $state = $game->toState();
    foreach (array_keys(hmGoods()) as $good) {
        $total = $state['bank'][$good];
        foreach ($state['players'] as $player) {
            $total += $player['goods'][$good];
        }
        hmSame(18, $total, $message . " [{$good}]");
    }
}

function hmDiscardFrom(array $hand, int $count): array
{
    $discard = hmGoods();
    foreach ($discard as $good => $_) {
        $take = min($count, $hand[$good]);
        $discard[$good] = $take;
        $count -= $take;
    }
    return $discard;
}

// Setup is forward then reverse, the fog starts on the mere, and setup pays from the bank.
$game = HearthmereGame::start(3, new ScriptedHearthmereRandomizer());
$initial = $game->viewFor(null);
hmSame('setup', $initial['phase'], 'new game starts in setup');
$mere = array_values(array_filter($initial['board']['hexes'], static fn (array $hex): bool => $hex['terrain'] === 'mere'))[0];
hmSame($mere['id'], $initial['board']['fog_hex'], 'fog starts on the mere');
$order = [];
while ($game->viewFor(null)['phase'] === 'setup') {
    $seat = $game->viewFor(null)['turn_seat'];
    $order[] = $seat;
    $choice = $game->viewFor($seat)['options']['setup'][0];
    $game->act($seat, 'setup_place', ['vertex' => $choice['vertex'], 'edge' => $choice['edges'][0]]);
}
hmSame([0, 1, 2, 2, 1, 0], $order, 'setup follows snake order');
hmSame(0, $game->viewFor(null)['turn_seat'], 'seat zero takes the first turn');
hmConserved($game, 'setup conserves goods');
hmSame($game->toState(), hmRestore($game->toState())->toState(), 'setup completion round-trips');

// Illegal actions are atomic.
$before = $game->toState();
hmRule(fn () => $game->act(1, 'roll', []), 'not_your_turn', 'wrong seat cannot roll');
hmSame($before, $game->toState(), 'illegal action leaves state unchanged');

// Ordinary rolling and all paid build types.
$game = hmSetup(2, new ScriptedHearthmereRandomizer([1, 1]));
$game->act(0, 'roll', []);
hmSame('main', $game->viewFor(null)['phase'], 'ordinary roll enters main');
$game = hmFund($game, [0 => hmGoods(8, 8, 8, 8, 8)]);
$trailEdge = $game->viewFor(0)['options']['trail_edges'][0];
$game->act(0, 'build_trail', ['edge' => $trailEdge]);
while ($game->viewFor(0)['options']['cottage_vertices'] === []) {
    $nextEdge = $game->viewFor(0)['options']['trail_edges'][0];
    $game->act(0, 'build_trail', ['edge' => $nextEdge]);
}
$cottageVertex = $game->viewFor(0)['options']['cottage_vertices'][0];
$game->act(0, 'build_cottage', ['vertex' => $cottageVertex]);
$setupCottage = array_values(array_filter($game->toState()['buildings'], static fn (array $b): bool => $b['seat'] === 0 && $b['kind'] === 'cottage'))[0];
$game->act(0, 'build_hall', ['vertex' => $setupCottage['vertex']]);
hmConserved($game, 'building conserves goods');

// Bank and player trades.
$game->act(0, 'bank_trade', ['give' => 'birch', 'want' => 'peat']);
$offerGive = hmGoods(0, 1, 0, 0, 0);
$offerWant = hmGoods(0, 0, 1, 0, 0);
$game = hmFund($game, [1 => hmGoods(0, 0, 1)]);
$game->act(0, 'offer_trade', ['give' => $offerGive, 'want' => $offerWant]);
$game->act(1, 'respond_trade', ['accept' => true]);
$game->act(0, 'confirm_trade', ['seat' => 1]);
hmSame(null, $game->viewFor(null)['pending']['trade'], 'confirmed trade closes');
hmConserved($game, 'trading conserves goods');

// A seven accepts discards in any order and blocks fog movement until all are paid.
$seven = hmSetup(3, new ScriptedHearthmereRandomizer([3, 4]));
$seven = hmFund($seven, [
    0 => hmGoods(2, 2, 2, 2, 1),
    1 => hmGoods(2, 2, 2, 2, 1),
    2 => hmGoods(2, 2, 2, 2, 1),
]);
$seven = hmRestore($seven->toState(), new ScriptedHearthmereRandomizer([3, 4]));
$seven->act(0, 'roll', []);
hmSame('discard', $seven->viewFor(null)['phase'], 'seven opens discard phase');
hmRule(fn () => $seven->act(0, 'move_fog', ['hex' => 0, 'victim_seat' => null]), 'wrong_phase', 'fog waits for discards');
foreach ([2, 0] as $seat) {
    $view = $seven->viewFor($seat);
    $seven->act($seat, 'discard', ['goods' => hmDiscardFrom($view['self']['goods'], $view['options']['discard_count'])]);
}
hmSame('discard', $seven->viewFor(null)['phase'], 'remaining player may discard later');
$view = $seven->viewFor(1);
$seven->act(1, 'discard', ['goods' => hmDiscardFrom($view['self']['goods'], $view['options']['discard_count'])]);
hmSame('fog', $seven->viewFor(null)['phase'], 'all discards release fog action');
hmConserved($seven, 'discarding conserves goods');

// Every playable tiding, including same-turn and second-card restrictions.
$base = hmSetup();
$baseState = $base->toState();
$baseState['phase'] = 'main';
$baseState['turn_seat'] = 0;
$baseState['turn'] = 8;
$baseState['players'][0]['goods'] = hmGoods(1, 0, 0, 0, 0);
$baseState['players'][1]['goods'] = hmGoods(0, 1, 0, 0, 0);
foreach (array_keys(hmGoods()) as $good) {
    $baseState['bank'][$good] = 18 - $baseState['players'][0]['goods'][$good] - $baseState['players'][1]['goods'][$good];
}
foreach (['lantern_watch', 'trailblazers', 'bounty', 'toll'] as $card) {
    $state = $baseState;
    $state['players'][0]['tidings'] = [['card' => $card, 'bought_turn' => 1]];
    $tiding = hmRestore($state);
    $input = ['card' => $card];
    if ($card === 'lantern_watch') {
        $target = $tiding->viewFor(0)['options']['fog_targets'][0];
        $input += ['hex' => $target['hex'], 'victim_seat' => $target['victims'][0] ?? null];
    } elseif ($card === 'trailblazers') {
        $edge = $tiding->viewFor(0)['options']['trail_edges'][0];
        $input += ['edges' => [$edge]];
    } elseif ($card === 'bounty') {
        $input += ['goods' => hmGoods(1, 1)];
    } else {
        $input += ['good' => 'peat'];
    }
    $tiding->act(0, 'play_tiding', $input);
    hmSame(0, count($tiding->toState()['players'][0]['tidings']), "{$card} is consumed");
    hmConserved($tiding, "{$card} conserves goods");
}
$sameTurn = $baseState;
$sameTurn['players'][0]['tidings'] = [['card' => 'bounty', 'bought_turn' => 8]];
$sameTurnGame = hmRestore($sameTurn);
hmRule(fn () => $sameTurnGame->act(0, 'play_tiding', ['card' => 'bounty', 'goods' => hmGoods(2)]), 'tiding_unavailable', 'new tiding cannot be played immediately');
$twice = $baseState;
$twice['players'][0]['tidings'] = [['card' => 'bounty', 'bought_turn' => 1], ['card' => 'toll', 'bought_turn' => 1]];
$twiceGame = hmRestore($twice);
$twiceGame->act(0, 'play_tiding', ['card' => 'bounty', 'goods' => hmGoods(2)]);
hmRule(fn () => $twiceGame->act(0, 'play_tiding', ['card' => 'toll', 'good' => 'peat']), 'tiding_already_played', 'only one tiding may be played');

// Viewer allow-list never exposes another hand, deck order, or hidden festival renown.
$hidden = $baseState;
$hidden['players'][1]['tidings'] = [['card' => 'festival', 'bought_turn' => 1], ['card' => 'lantern_watch', 'bought_turn' => 1]];
$hiddenGame = hmRestore($hidden);
$view = $hiddenGame->viewFor(0);
hmSame(2, $view['players'][1]['tidings_count'], 'opponent exposes only tiding count');
hmSame(2, $view['players'][1]['renown'], 'opponent festival renown remains hidden');
$encoded = json_encode($view, JSON_THROW_ON_ERROR);
hmTrue(!str_contains($encoded, 'festival'), 'opponent festival identity is absent');
hmTrue(!array_key_exists('deck', $view), 'deck order is absent');
hmSame(null, $hiddenGame->viewFor(null)['self'], 'spectator has no private hand');

// Longest trail handles loops/branches and an opponent building breaks passage.
$island = $base->toState()['island'];
$islandObject = Wowie\Api\Hearthmere\Island::fromArray($island);
$edges = [];
foreach ($islandObject->vertexEdges(0) as $edge) {
    $edges[] = ['edge' => $edge, 'seat' => 0];
}
hmTrue(TrailNetwork::longest($islandObject, 0, $edges, []) <= count($edges), 'trail search never reuses an edge');
if (count($edges) >= 2) {
    $shared = array_values(array_intersect($islandObject->edgeVertices($edges[0]['edge']), $islandObject->edgeVertices($edges[1]['edge'])))[0];
    hmSame(1, TrailNetwork::longest($islandObject, 0, $edges, [['vertex' => $shared, 'seat' => 1, 'kind' => 'cottage']]), 'opponent building blocks continuation');
}

// Leaving in setup and on turn skips the departed seat; last player wins.
$leaving = HearthmereGame::start(3, new ScriptedHearthmereRandomizer());
$leaving->act(0, 'leave', []);
hmSame(1, $leaving->viewFor(null)['turn_seat'], 'setup skips a departed seat');
$leaving->act(1, 'leave', []);
hmSame('finished', $leaving->viewFor(null)['phase'], 'last player finishes the game');
hmSame('last_player', $leaving->viewFor(null)['termination'], 'last-player termination is recorded');

// Ten renown reached during the current turn wins.
$win = $baseState;
$vertices = array_column($win['island']['vertices'], 'id');
$win['buildings'] = [];
foreach (array_slice($vertices, 0, 4) as $vertex) {
    $win['buildings'][] = ['vertex' => $vertex, 'seat' => 0, 'kind' => 'hall'];
}
foreach (array_slice($vertices, 10, 2) as $vertex) {
    $win['buildings'][] = ['vertex' => $vertex, 'seat' => 0, 'kind' => 'cottage'];
}
$win['players'][0]['tidings'] = [['card' => 'toll', 'bought_turn' => 1]];
$winningGame = hmRestore($win);
$winningGame->act(0, 'play_tiding', ['card' => 'toll', 'good' => 'peat']);
hmSame('finished', $winningGame->viewFor(null)['phase'], 'ten renown wins during own turn');
hmSame('renown', $winningGame->viewFor(null)['termination'], 'renown termination is recorded');
hmSame(0, $winningGame->viewFor(null)['winner_seat'], 'current player is the renown winner');

// Options expose only legal action types and applicable placement lists.
$rollOptionsState = $base->toState();
$rollOptionsState['phase'] = 'roll';
$rollOptionsState['turn_seat'] = 0;
$rollOptionsState['turn'] = 3;
$rollOptionsState['players'][0]['tidings'] = [['card' => 'trailblazers', 'bought_turn' => 1]];
$rollOptions = hmRestore($rollOptionsState)->viewFor(0)['options'];
hmTrue(in_array('trailblazers', $rollOptions['playable_tidings'], true), 'trailblazers is playable before rolling');
hmTrue($rollOptions['trail_edges'] !== [], 'roll-phase trailblazers exposes legal edges');

$poorState = $base->toState();
$poorState['phase'] = 'main';
$poorState['turn_seat'] = 0;
$poorState['turn'] = 3;
foreach ($poorState['players'] as &$player) {
    $player['goods'] = hmGoods();
}
unset($player);
$poorState['bank'] = hmGoods(18, 18, 18, 18, 18);
$poorOptions = hmRestore($poorState)->viewFor(0)['options'];
foreach (['build_trail', 'build_cottage', 'build_hall', 'buy_tiding', 'bank_trade', 'offer_trade'] as $action) {
    hmTrue(!in_array($action, $poorOptions['actions'], true), "unaffordable {$action} is not offered");
}
hmTrue(in_array('end_turn', $poorOptions['actions'], true), 'end turn remains legal without goods');

$spentState = $poorState;
$spentState['trails'] = [];
foreach (array_slice($spentState['island']['edges'], 0, 14) as $edge) {
    $spentState['trails'][] = ['edge' => $edge['id'], 'seat' => 0];
}
$spentState['buildings'] = [];
foreach (array_slice($spentState['island']['vertices'], 0, 5) as $vertex) {
    $spentState['buildings'][] = ['vertex' => $vertex['id'], 'seat' => 0, 'kind' => 'cottage'];
}
foreach (array_slice($spentState['island']['vertices'], 10, 4) as $vertex) {
    $spentState['buildings'][] = ['vertex' => $vertex['id'], 'seat' => 0, 'kind' => 'hall'];
}
$spentOptions = hmRestore($spentState)->viewFor(0)['options'];
hmSame([], $spentOptions['trail_edges'], 'exhausted trail supply has no options');
hmSame([], $spentOptions['cottage_vertices'], 'exhausted cottage supply has no options');
hmSame([], $spentOptions['hall_vertices'], 'exhausted hall supply has no options');

echo "Hearthmere rules tests passed.\n";
