<?php

declare(strict_types=1);

namespace Wowie\Api\Hearthmere;

final class HearthmereGame
{
    private const GOODS = ['birch', 'peat', 'salt', 'barley', 'copper'];
    private const COSTS = [
        'trail' => ['birch' => 1, 'peat' => 0, 'salt' => 1, 'barley' => 0, 'copper' => 0],
        'cottage' => ['birch' => 1, 'peat' => 2, 'salt' => 0, 'barley' => 1, 'copper' => 0],
        'hall' => ['birch' => 0, 'peat' => 0, 'salt' => 1, 'barley' => 1, 'copper' => 3],
        'tiding' => ['birch' => 0, 'peat' => 0, 'salt' => 1, 'barley' => 1, 'copper' => 1],
    ];

    /**
     * @param list<array{seat:int,goods:array<string,int>,tidings:list<array{card:string,bought_turn:int}>,lanterns_played:int,left:bool}> $players
     * @param list<array{edge:int,seat:int}> $trails
     * @param list<array{vertex:int,seat:int,kind:string}> $buildings
     * @param list<string> $deck
     * @param list<int> $setupOrder
     * @param array<int,int> $pendingDiscards
     * @param array<string,mixed>|null $trade
     * @param list<array{seq:int,seat:?int,text:string}> $log
     */
    private function __construct(
        private Island $island,
        private Randomizer $random,
        private int $seatCount,
        private array $players,
        private array $trails,
        private array $buildings,
        private array $bank,
        private array $deck,
        private string $phase,
        private ?int $turnSeat,
        private int $turn,
        private ?array $dice,
        private array $setupOrder,
        private int $setupIndex,
        private array $pendingDiscards,
        private ?array $trade,
        private int $fogHex,
        private bool $tidingPlayed,
        private ?int $longestHolder,
        private ?int $lanternHolder,
        private bool $abandonedTurn,
        private array $log,
        private ?int $winnerSeat,
        private ?string $termination,
    ) {
    }

    public static function start(int $seatCount, Randomizer $random): self
    {
        if ($seatCount < 2 || $seatCount > 4) {
            throw new \InvalidArgumentException('Hearthmere requires between two and four seats.');
        }
        $island = Island::generate($random);
        $mere = null;
        foreach ($island->toArray()['hexes'] as $hex) {
            if ($hex['terrain'] === 'mere') {
                $mere = $hex['id'];
                break;
            }
        }
        if ($mere === null) {
            throw new HearthmereRuleException('invalid_island', 'The island has no mere.');
        }
        $players = [];
        for ($seat = 0; $seat < $seatCount; $seat++) {
            $players[] = [
                'seat' => $seat,
                'goods' => self::emptyGoods(),
                'tidings' => [],
                'lanterns_played' => 0,
                'left' => false,
            ];
        }
        $forward = range(0, $seatCount - 1);
        $setupOrder = [...$forward, ...array_reverse($forward)];
        return new self(
            $island,
            $random,
            $seatCount,
            $players,
            [],
            [],
            array_fill_keys(self::GOODS, 18),
            TidingDeck::shuffled($random),
            'setup',
            $setupOrder[0],
            0,
            null,
            $setupOrder,
            0,
            [],
            null,
            $mere,
            false,
            null,
            null,
            false,
            [],
            null,
            null,
        );
    }

    /** @param array<string,mixed> $state */
    public static function fromState(array $state, Randomizer $random): self
    {
        try {
            $island = Island::fromArray(is_array($state['island'] ?? null) ? $state['island'] : []);
            $seatCount = $state['seat_count'] ?? null;
            if (!is_int($seatCount) || $seatCount < 2 || $seatCount > 4) {
                self::fail('invalid_state', 'The seat count is invalid.');
            }
            $players = $state['players'] ?? null;
            if (!is_array($players) || !array_is_list($players) || count($players) !== $seatCount) {
                self::fail('invalid_state', 'The players are invalid.');
            }
            $normalizedPlayers = [];
            foreach ($players as $seat => $player) {
                if (!is_array($player) || ($player['seat'] ?? null) !== $seat || !is_bool($player['left'] ?? null)
                    || !is_int($player['lanterns_played'] ?? null) || $player['lanterns_played'] < 0
                    || !is_array($player['tidings'] ?? null) || !array_is_list($player['tidings'])) {
                    self::fail('invalid_state', 'A player is invalid.');
                }
                $tidings = [];
                foreach ($player['tidings'] as $tiding) {
                    if (!is_array($tiding) || !is_string($tiding['card'] ?? null)
                        || !array_key_exists($tiding['card'], TidingDeck::COUNTS) || !is_int($tiding['bought_turn'] ?? null)) {
                        self::fail('invalid_state', 'A tiding is invalid.');
                    }
                    $tidings[] = ['card' => $tiding['card'], 'bought_turn' => $tiding['bought_turn']];
                }
                $normalizedPlayers[] = [
                    'seat' => $seat,
                    'goods' => self::goodsMap($player['goods'] ?? null, 'invalid_state'),
                    'tidings' => $tidings,
                    'lanterns_played' => $player['lanterns_played'],
                    'left' => $player['left'],
                ];
            }
            $trails = self::stateTrails($state['trails'] ?? null, $seatCount, $island);
            $buildings = self::stateBuildings($state['buildings'] ?? null, $seatCount, $island);
            $bank = self::goodsMap($state['bank'] ?? null, 'invalid_state');
            $deck = $state['deck'] ?? null;
            if (!is_array($deck) || !array_is_list($deck) || !TidingDeck::validCards($deck)) {
                self::fail('invalid_state', 'The tiding deck is invalid.');
            }
            $phase = $state['phase'] ?? null;
            if (!is_string($phase) || !in_array($phase, ['setup', 'roll', 'discard', 'fog', 'main', 'finished'], true)) {
                self::fail('invalid_state', 'The phase is invalid.');
            }
            $turnSeat = $state['turn_seat'] ?? null;
            if ($turnSeat !== null && (!is_int($turnSeat) || $turnSeat < 0 || $turnSeat >= $seatCount)) {
                self::fail('invalid_state', 'The turn seat is invalid.');
            }
            $turn = $state['turn'] ?? null;
            if (!is_int($turn) || $turn < 0) {
                self::fail('invalid_state', 'The turn is invalid.');
            }
            $dice = $state['dice'] ?? null;
            if ($dice !== null && (!is_array($dice) || !array_is_list($dice) || count($dice) !== 2 || !is_int($dice[0]) || !is_int($dice[1]))) {
                self::fail('invalid_state', 'The dice are invalid.');
            }
            $setupOrder = $state['setup_order'] ?? null;
            $setupIndex = $state['setup_index'] ?? null;
            if (!is_array($setupOrder) || !array_is_list($setupOrder) || !is_int($setupIndex)
                || $setupIndex < 0 || $setupIndex > count($setupOrder)) {
                self::fail('invalid_state', 'The setup cursor is invalid.');
            }
            foreach ($setupOrder as $setupSeat) {
                if (!is_int($setupSeat) || $setupSeat < 0 || $setupSeat >= $seatCount) {
                    self::fail('invalid_state', 'The setup order is invalid.');
                }
            }
            $pending = $state['pending_discards'] ?? null;
            if (!is_array($pending)) {
                self::fail('invalid_state', 'Pending discards are invalid.');
            }
            $pendingDiscards = [];
            foreach ($pending as $seat => $count) {
                $seat = (int) $seat;
                if ($seat < 0 || $seat >= $seatCount || !is_int($count) || $count < 1) {
                    self::fail('invalid_state', 'A pending discard is invalid.');
                }
                $pendingDiscards[$seat] = $count;
            }
            $fogHex = $state['fog_hex'] ?? null;
            if (!is_int($fogHex)) {
                self::fail('invalid_state', 'The fog hex is invalid.');
            }
            $island->hexVertices($fogHex);
            $log = $state['log'] ?? null;
            if (!is_array($log) || !array_is_list($log)) {
                self::fail('invalid_state', 'The log is invalid.');
            }
            $termination = $state['termination'] ?? null;
            if ($termination !== null && !in_array($termination, ['renown', 'last_player'], true)) {
                self::fail('invalid_state', 'The termination is invalid.');
            }
            return new self(
                $island,
                $random,
                $seatCount,
                $normalizedPlayers,
                $trails,
                $buildings,
                $bank,
                array_values($deck),
                $phase,
                $turnSeat,
                $turn,
                $dice,
                array_map('intval', $setupOrder),
                $setupIndex,
                $pendingDiscards,
                self::stateTrade($state['trade'] ?? null, $seatCount),
                $fogHex,
                (bool) ($state['tiding_played'] ?? false),
                ($state['longest_holder'] ?? null) === null ? null : (int) $state['longest_holder'],
                ($state['lantern_holder'] ?? null) === null ? null : (int) $state['lantern_holder'],
                (bool) ($state['abandoned_turn'] ?? false),
                array_values($log),
                ($state['winner_seat'] ?? null) === null ? null : (int) $state['winner_seat'],
                $termination,
            );
        } catch (HearthmereRuleException $error) {
            if ($error->ruleCode === 'invalid_state') {
                throw $error;
            }
            throw new HearthmereRuleException('invalid_state', 'The stored Hearthmere state is invalid.');
        }
    }

    /** @return array<string,mixed> */
    public function toState(): array
    {
        return [
            'island' => $this->island->toArray(),
            'seat_count' => $this->seatCount,
            'players' => $this->players,
            'trails' => $this->trails,
            'buildings' => $this->buildings,
            'bank' => $this->bank,
            'deck' => $this->deck,
            'phase' => $this->phase,
            'turn_seat' => $this->turnSeat,
            'turn' => $this->turn,
            'dice' => $this->dice,
            'setup_order' => $this->setupOrder,
            'setup_index' => $this->setupIndex,
            'pending_discards' => $this->pendingDiscards,
            'trade' => $this->trade,
            'fog_hex' => $this->fogHex,
            'tiding_played' => $this->tidingPlayed,
            'longest_holder' => $this->longestHolder,
            'lantern_holder' => $this->lanternHolder,
            'abandoned_turn' => $this->abandonedTurn,
            'log' => $this->log,
            'winner_seat' => $this->winnerSeat,
            'termination' => $this->termination,
        ];
    }

    /** @param array<string,mixed> $input */
    public function act(int $seat, string $type, array $input): void
    {
        $backup = $this->toState();
        try {
            $this->assertSeat($seat);
            if ($this->phase === 'finished') {
                self::fail('game_finished', 'The game is finished.');
            }
            switch ($type) {
                case 'setup_place': $this->setupPlace($seat, $input); break;
                case 'roll': $this->roll($seat); break;
                case 'discard': $this->discard($seat, $input); break;
                case 'move_fog': $this->moveFog($seat, $input); break;
                case 'build_trail': $this->buildTrail($seat, $input); break;
                case 'build_cottage': $this->buildCottage($seat, $input); break;
                case 'build_hall': $this->buildHall($seat, $input); break;
                case 'buy_tiding': $this->buyTiding($seat); break;
                case 'bank_trade': $this->bankTrade($seat, $input); break;
                case 'offer_trade': $this->offerTrade($seat, $input); break;
                case 'respond_trade': $this->respondTrade($seat, $input); break;
                case 'confirm_trade': $this->confirmTrade($seat, $input); break;
                case 'cancel_trade': $this->cancelTrade($seat); break;
                case 'play_tiding': $this->playTiding($seat, $input); break;
                case 'end_turn': $this->endTurn($seat); break;
                case 'leave': $this->leave($seat); break;
                default: self::fail('unknown_action', 'Unknown Hearthmere action.');
            }
        } catch (HearthmereRuleException $error) {
            $this->copyFrom(self::fromState($backup, $this->random));
            throw $error;
        }
    }

    /** @return array<string,mixed> */
    public function viewFor(?int $seat): array
    {
        $viewer = $seat !== null && $seat >= 0 && $seat < $this->seatCount ? $seat : null;
        $finished = $this->phase === 'finished';
        $players = [];
        foreach ($this->players as $player) {
            $playerSeat = $player['seat'];
            $players[] = [
                'seat' => $playerSeat,
                'goods_count' => array_sum($player['goods']),
                'tidings_count' => count($player['tidings']),
                'lanterns_played' => $player['lanterns_played'],
                'trail_length' => TrailNetwork::longest($this->island, $playerSeat, $this->trails, $this->buildings),
                'renown' => $this->renown($playerSeat, $finished),
                'trails_left' => 14 - $this->pieceCount('trail', $playerSeat),
                'cottages_left' => 5 - $this->pieceCount('cottage', $playerSeat),
                'halls_left' => 4 - $this->pieceCount('hall', $playerSeat),
                'left' => $player['left'],
                'longest_trail' => $this->longestHolder === $playerSeat,
                'lantern_keeper' => $this->lanternHolder === $playerSeat,
            ];
        }
        $self = null;
        if ($viewer !== null) {
            $self = [
                'seat' => $viewer,
                'goods' => $this->players[$viewer]['goods'],
                'tidings' => array_map(fn (array $card): array => [
                    'card' => $card['card'],
                    'playable' => $this->cardPlayable($viewer, $card),
                ], $this->players[$viewer]['tidings']),
                'renown_total' => $this->renown($viewer, true),
                'rates' => $this->ratesFor($viewer),
            ];
        }
        $board = $this->island->toArray();
        $board['fog_hex'] = $this->fogHex;
        return [
            'phase' => $this->phase,
            'turn_seat' => $this->turnSeat,
            'turn' => $this->turn,
            'dice' => $this->dice,
            'board' => $board,
            'trails' => $this->trails,
            'buildings' => $this->buildings,
            'players' => $players,
            'self' => $self,
            'bank' => $this->bank,
            'deck_count' => count($this->deck),
            'pending' => $this->pendingView(),
            'options' => $viewer === null ? null : $this->optionsFor($viewer),
            'log' => array_map(static fn (array $entry): array => [
                'seq' => (int) $entry['seq'],
                'seat' => $entry['seat'] === null ? null : (int) $entry['seat'],
                'text' => (string) $entry['text'],
            ], $this->log),
            'winner_seat' => $this->winnerSeat,
            'termination' => $this->termination,
        ];
    }

    /** @param array<string,mixed> $input */
    private function setupPlace(int $seat, array $input): void
    {
        $this->assertPhase('setup');
        $this->assertPresent($seat);
        if ($seat !== $this->turnSeat) {
            self::fail('not_your_turn', 'It is not this seat\'s setup placement.');
        }
        $vertex = self::inputInt($input, 'vertex');
        $edge = self::inputInt($input, 'edge');
        $this->assertOpenBuildingVertex($vertex);
        if (!in_array($edge, $this->island->vertexEdges($vertex), true)) {
            self::fail('illegal_setup', 'The setup trail must adjoin the cottage.');
        }
        if ($this->trailAt($edge) !== null) {
            self::fail('occupied_edge', 'That edge already has a trail.');
        }
        $this->buildings[] = ['vertex' => $vertex, 'seat' => $seat, 'kind' => 'cottage'];
        $this->trails[] = ['edge' => $edge, 'seat' => $seat];
        if ($this->pieceCount('cottage', $seat) === 2) {
            foreach ($this->island->vertexHexes($vertex) as $hexId) {
                $terrain = $this->island->toArray()['hexes'][$hexId]['terrain'];
                if ($terrain !== 'mere' && $this->bank[$terrain] > 0) {
                    $this->bank[$terrain]--;
                    $this->players[$seat]['goods'][$terrain]++;
                }
            }
        }
        $this->addLog($seat, "Seat {$seat} placed a cottage and trail.");
        $this->setupIndex++;
        $this->advanceSetup();
    }

    private function roll(int $seat): void
    {
        $this->assertTurn($seat, 'roll');
        $a = $this->random->rollDie();
        $b = $this->random->rollDie();
        if ($a < 1 || $a > 6 || $b < 1 || $b > 6) {
            self::fail('invalid_randomizer', 'The randomizer returned an invalid die.');
        }
        $this->dice = [$a, $b];
        $sum = $a + $b;
        $this->addLog($seat, "Seat {$seat} rolled {$sum}.");
        if ($sum === 7) {
            $this->pendingDiscards = [];
            foreach ($this->players as $player) {
                if ($player['left']) {
                    continue;
                }
                $count = array_sum($player['goods']);
                if ($count > 8) {
                    $this->pendingDiscards[$player['seat']] = intdiv($count, 2);
                }
            }
            $this->phase = $this->pendingDiscards === [] ? 'fog' : 'discard';
            return;
        }
        $this->distribute($sum);
        $this->phase = 'main';
    }

    /** @param array<string,mixed> $input */
    private function discard(int $seat, array $input): void
    {
        $this->assertPhase('discard');
        $this->assertPresent($seat);
        $needed = $this->pendingDiscards[$seat] ?? null;
        if ($needed === null) {
            self::fail('not_pending', 'This seat does not owe a discard.');
        }
        $goods = self::goodsMap($input['goods'] ?? null, 'invalid_goods');
        if (array_sum($goods) !== $needed || !$this->canAfford($seat, $goods)) {
            self::fail('invalid_discard', 'The discard must exactly match the amount owed.');
        }
        $this->transferToBank($seat, $goods);
        unset($this->pendingDiscards[$seat]);
        $this->addLog($seat, "Seat {$seat} discarded {$needed} goods.");
        $this->afterDiscards();
    }

    /** @param array<string,mixed> $input */
    private function moveFog(int $seat, array $input): void
    {
        $this->assertTurn($seat, 'fog');
        $hex = self::inputInt($input, 'hex');
        $victim = self::inputNullableInt($input, 'victim_seat');
        $this->resolveFog($seat, $hex, $victim);
        $this->phase = 'main';
        $this->addLog($seat, "Seat {$seat} moved the fog and may have taken a good.");
    }

    /** @param array<string,mixed> $input */
    private function buildTrail(int $seat, array $input): void
    {
        $this->assertTurn($seat, 'main');
        $edge = self::inputInt($input, 'edge');
        $this->assertCanBuildTrail($seat, $edge, $this->trails);
        $this->payCost($seat, self::COSTS['trail']);
        $this->trails[] = ['edge' => $edge, 'seat' => $seat];
        $this->addLog($seat, "Seat {$seat} built a trail.");
        $this->refreshAwardsAndWinner();
    }

    /** @param array<string,mixed> $input */
    private function buildCottage(int $seat, array $input): void
    {
        $this->assertTurn($seat, 'main');
        $vertex = self::inputInt($input, 'vertex');
        if ($this->pieceCount('cottage', $seat) >= 5) {
            self::fail('supply_exhausted', 'No cottages remain.');
        }
        $this->assertOpenBuildingVertex($vertex);
        $ownTrail = false;
        foreach ($this->island->vertexEdges($vertex) as $edge) {
            if (($this->trailAt($edge)['seat'] ?? null) === $seat) {
                $ownTrail = true;
                break;
            }
        }
        if (!$ownTrail) {
            self::fail('disconnected', 'A cottage needs an adjoining trail.');
        }
        $holderLength = $this->longestHolder === null
            ? null
            : TrailNetwork::longest($this->island, $this->longestHolder, $this->trails, $this->buildings);
        $this->payCost($seat, self::COSTS['cottage']);
        $this->buildings[] = ['vertex' => $vertex, 'seat' => $seat, 'kind' => 'cottage'];
        $holderBroken = $this->longestHolder !== null && $holderLength !== null
            && TrailNetwork::longest($this->island, $this->longestHolder, $this->trails, $this->buildings) < $holderLength;
        $this->addLog($seat, "Seat {$seat} built a cottage.");
        $this->refreshAwardsAndWinner($holderBroken);
    }

    /** @param array<string,mixed> $input */
    private function buildHall(int $seat, array $input): void
    {
        $this->assertTurn($seat, 'main');
        $vertex = self::inputInt($input, 'vertex');
        if ($this->pieceCount('hall', $seat) >= 4) {
            self::fail('supply_exhausted', 'No halls remain.');
        }
        $index = $this->buildingIndexAt($vertex);
        if ($index === null || $this->buildings[$index]['seat'] !== $seat || $this->buildings[$index]['kind'] !== 'cottage') {
            self::fail('illegal_upgrade', 'A hall must replace your cottage.');
        }
        $this->payCost($seat, self::COSTS['hall']);
        $this->buildings[$index]['kind'] = 'hall';
        $this->addLog($seat, "Seat {$seat} upgraded a cottage to a hall.");
        $this->refreshAwardsAndWinner();
    }

    private function buyTiding(int $seat): void
    {
        $this->assertTurn($seat, 'main');
        if ($this->deck === []) {
            self::fail('deck_empty', 'No tidings remain.');
        }
        $this->payCost($seat, self::COSTS['tiding']);
        $card = array_shift($this->deck);
        $this->players[$seat]['tidings'][] = ['card' => $card, 'bought_turn' => $this->turn];
        $this->addLog($seat, "Seat {$seat} bought a tiding.");
        $this->refreshAwardsAndWinner();
    }

    /** @param array<string,mixed> $input */
    private function bankTrade(int $seat, array $input): void
    {
        $this->assertTurn($seat, 'main');
        $give = self::inputGood($input, 'give');
        $want = self::inputGood($input, 'want');
        if ($give === $want) {
            self::fail('invalid_trade', 'A bank trade must exchange different goods.');
        }
        $rate = $this->ratesFor($seat)[$give];
        if ($this->players[$seat]['goods'][$give] < $rate) {
            self::fail('unaffordable', 'The bank trade is unaffordable.');
        }
        if ($this->bank[$want] < 1) {
            self::fail('bank_shortage', 'The requested bank good is unavailable.');
        }
        $this->players[$seat]['goods'][$give] -= $rate;
        $this->bank[$give] += $rate;
        $this->bank[$want]--;
        $this->players[$seat]['goods'][$want]++;
        $this->addLog($seat, "Seat {$seat} traded with the bank.");
    }

    /** @param array<string,mixed> $input */
    private function offerTrade(int $seat, array $input): void
    {
        $this->assertTurn($seat, 'main');
        if ($this->trade !== null) {
            self::fail('trade_open', 'A trade offer is already open.');
        }
        $give = self::goodsMap($input['give'] ?? null, 'invalid_trade');
        $want = self::goodsMap($input['want'] ?? null, 'invalid_trade');
        if (array_sum($give) < 1 || array_sum($want) < 1 || !$this->canAfford($seat, $give)) {
            self::fail('invalid_trade', 'A trade offer must be non-empty and affordable.');
        }
        foreach (self::GOODS as $good) {
            if ($give[$good] > 0 && $want[$good] > 0) {
                self::fail('invalid_trade', 'Trade sides may not share a good.');
            }
        }
        $responses = [];
        foreach ($this->players as $player) {
            if ($player['seat'] !== $seat && !$player['left']) {
                $responses[$player['seat']] = 'waiting';
            }
        }
        $this->trade = ['seat' => $seat, 'give' => $give, 'want' => $want, 'responses' => $responses];
        $this->addLog($seat, "Seat {$seat} opened a trade offer.");
    }

    /** @param array<string,mixed> $input */
    private function respondTrade(int $seat, array $input): void
    {
        $this->assertPresent($seat);
        if ($this->phase !== 'main' || $this->trade === null || !array_key_exists($seat, $this->trade['responses'])) {
            self::fail('not_pending', 'This seat has no trade response pending.');
        }
        if ($this->trade['responses'][$seat] !== 'waiting') {
            self::fail('already_responded', 'This seat already responded.');
        }
        if (!is_bool($input['accept'] ?? null)) {
            self::fail('invalid_input', 'The trade response must be boolean.');
        }
        if ($input['accept'] && !$this->canAfford($seat, $this->trade['want'])) {
            self::fail('unaffordable', 'The accepting seat cannot afford the trade.');
        }
        $this->trade['responses'][$seat] = $input['accept'] ? 'accepted' : 'declined';
        $this->addLog($seat, "Seat {$seat} responded to a trade offer.");
    }

    /** @param array<string,mixed> $input */
    private function confirmTrade(int $seat, array $input): void
    {
        $this->assertTurn($seat, 'main');
        $other = self::inputInt($input, 'seat');
        if ($this->trade === null || $this->trade['seat'] !== $seat || ($this->trade['responses'][$other] ?? null) !== 'accepted') {
            self::fail('invalid_trade', 'That accepted trade is not available.');
        }
        if (!$this->canAfford($seat, $this->trade['give']) || !$this->canAfford($other, $this->trade['want'])) {
            self::fail('stale_trade', 'A hand changed after the trade was accepted.');
        }
        foreach (self::GOODS as $good) {
            $this->players[$seat]['goods'][$good] += $this->trade['want'][$good] - $this->trade['give'][$good];
            $this->players[$other]['goods'][$good] += $this->trade['give'][$good] - $this->trade['want'][$good];
        }
        $this->trade = null;
        $this->addLog($seat, "Seat {$seat} completed a player trade.");
    }

    private function cancelTrade(int $seat): void
    {
        $this->assertTurn($seat, 'main');
        if ($this->trade === null || $this->trade['seat'] !== $seat) {
            self::fail('invalid_trade', 'There is no trade to cancel.');
        }
        $this->trade = null;
        $this->addLog($seat, "Seat {$seat} cancelled a trade offer.");
    }

    /** @param array<string,mixed> $input */
    private function playTiding(int $seat, array $input): void
    {
        $this->assertPresent($seat);
        if ($this->turnSeat !== $seat) {
            self::fail('not_your_turn', 'Only the current player may play a tiding.');
        }
        if (!in_array($this->phase, ['roll', 'main'], true)) {
            self::fail('wrong_phase', 'A tiding may only be played before or after the roll.');
        }
        if ($this->tidingPlayed) {
            self::fail('tiding_already_played', 'Only one tiding may be played per turn.');
        }
        $card = $input['card'] ?? null;
        if (!is_string($card) || !array_key_exists($card, TidingDeck::COUNTS) || $card === 'festival') {
            self::fail('invalid_tiding', 'That tiding cannot be played.');
        }
        $cardIndex = null;
        foreach ($this->players[$seat]['tidings'] as $index => $owned) {
            if ($owned['card'] === $card && $owned['bought_turn'] !== $this->turn) {
                $cardIndex = $index;
                break;
            }
        }
        if ($cardIndex === null) {
            self::fail('tiding_unavailable', 'That tiding is not playable this turn.');
        }

        if ($card === 'lantern_watch') {
            $this->resolveFog($seat, self::inputInt($input, 'hex'), self::inputNullableInt($input, 'victim_seat'));
        } elseif ($card === 'trailblazers') {
            $edges = $input['edges'] ?? null;
            if (!is_array($edges) || !array_is_list($edges) || count($edges) < 1 || count($edges) > 2 || count(array_unique($edges, SORT_REGULAR)) !== count($edges)) {
                self::fail('invalid_tiding', 'Trailblazers needs one or two different edges.');
            }
            $nextTrails = $this->trails;
            foreach ($edges as $edge) {
                if (!is_int($edge)) {
                    self::fail('invalid_tiding', 'Trailblazer edges must be integers.');
                }
                $this->assertCanBuildTrail($seat, $edge, $nextTrails);
                $nextTrails[] = ['edge' => $edge, 'seat' => $seat];
            }
            $this->trails = $nextTrails;
        } elseif ($card === 'bounty') {
            $goods = self::goodsMap($input['goods'] ?? null, 'invalid_tiding');
            if (array_sum($goods) !== 2) {
                self::fail('invalid_tiding', 'Bounty must name exactly two goods.');
            }
            foreach (self::GOODS as $good) {
                if ($this->bank[$good] < $goods[$good]) {
                    self::fail('bank_shortage', 'The bank cannot pay that bounty.');
                }
            }
            foreach (self::GOODS as $good) {
                $this->bank[$good] -= $goods[$good];
                $this->players[$seat]['goods'][$good] += $goods[$good];
            }
        } elseif ($card === 'toll') {
            $good = self::inputGood($input, 'good');
            foreach ($this->players as $other) {
                $otherSeat = $other['seat'];
                if ($otherSeat !== $seat && !$other['left'] && $this->players[$otherSeat]['goods'][$good] > 0) {
                    $this->players[$otherSeat]['goods'][$good]--;
                    $this->players[$seat]['goods'][$good]++;
                }
            }
        }

        array_splice($this->players[$seat]['tidings'], $cardIndex, 1);
        $this->tidingPlayed = true;
        if ($card === 'lantern_watch') {
            $this->players[$seat]['lanterns_played']++;
        }
        $this->addLog($seat, "Seat {$seat} played {$card}.");
        $this->refreshAwardsAndWinner();
    }

    private function endTurn(int $seat): void
    {
        $this->assertTurn($seat, 'main');
        $this->trade = null;
        $this->addLog($seat, "Seat {$seat} ended the turn.");
        $this->advanceTurn();
    }

    private function leave(int $seat): void
    {
        $this->assertPresent($seat);
        $wasTurn = $this->turnSeat === $seat;
        $this->players[$seat]['left'] = true;
        if (isset($this->pendingDiscards[$seat])) {
            $this->randomDiscard($seat, $this->pendingDiscards[$seat]);
            unset($this->pendingDiscards[$seat]);
        }
        if ($this->trade !== null) {
            if ($this->trade['seat'] === $seat) {
                $this->trade = null;
            } elseif (isset($this->trade['responses'][$seat])) {
                $this->trade['responses'][$seat] = 'declined';
            }
        }
        $this->addLog($seat, "Seat {$seat} left the game.");
        $remaining = array_values(array_filter($this->players, static fn (array $player): bool => !$player['left']));
        if (count($remaining) === 1) {
            $this->finish($remaining[0]['seat'], 'last_player');
            return;
        }
        if ($this->phase !== 'setup') {
            $this->refreshAwardsAndWinner();
            if ($this->phase === 'finished') {
                return;
            }
        }
        if ($this->phase === 'setup') {
            if ($wasTurn) {
                $this->setupIndex++;
            }
            $this->advanceSetup();
            return;
        }
        if ($this->phase === 'discard') {
            if ($wasTurn) {
                $this->abandonedTurn = true;
            }
            $this->afterDiscards();
            return;
        }
        if ($wasTurn) {
            $this->advanceTurn();
        }
    }

    private function advanceSetup(): void
    {
        while ($this->setupIndex < count($this->setupOrder) && $this->players[$this->setupOrder[$this->setupIndex]]['left']) {
            $this->setupIndex++;
        }
        if ($this->setupIndex >= count($this->setupOrder)) {
            $this->phase = 'roll';
            $this->turnSeat = $this->nextPresent(-1);
            $this->turn = 1;
            $this->dice = null;
            return;
        }
        $this->turnSeat = $this->setupOrder[$this->setupIndex];
    }

    private function afterDiscards(): void
    {
        if ($this->pendingDiscards !== []) {
            return;
        }
        if ($this->abandonedTurn || ($this->turnSeat !== null && $this->players[$this->turnSeat]['left'])) {
            $this->advanceTurn();
        } else {
            $this->phase = 'fog';
        }
    }

    private function advanceTurn(): void
    {
        if ($this->turnSeat === null) {
            return;
        }
        $this->turnSeat = $this->nextPresent($this->turnSeat);
        $this->turn++;
        $this->phase = 'roll';
        $this->dice = null;
        $this->pendingDiscards = [];
        $this->trade = null;
        $this->tidingPlayed = false;
        $this->abandonedTurn = false;
        if ($this->renown($this->turnSeat, true) >= 10) {
            $this->finish($this->turnSeat, 'renown');
        }
    }

    private function nextPresent(int $after): int
    {
        for ($offset = 1; $offset <= $this->seatCount; $offset++) {
            $seat = ($after + $offset + $this->seatCount) % $this->seatCount;
            if (!$this->players[$seat]['left']) {
                return $seat;
            }
        }
        self::fail('invalid_state', 'No active seat remains.');
    }

    private function distribute(int $number): void
    {
        $owed = array_fill_keys(self::GOODS, []);
        foreach ($this->buildings as $building) {
            if ($this->players[$building['seat']]['left']) {
                continue;
            }
            foreach ($this->island->vertexHexes($building['vertex']) as $hexId) {
                $hex = $this->island->toArray()['hexes'][$hexId];
                if ($hexId === $this->fogHex || $hex['number'] !== $number || $hex['terrain'] === 'mere') {
                    continue;
                }
                $owed[$hex['terrain']][$building['seat']] = ($owed[$hex['terrain']][$building['seat']] ?? 0)
                    + ($building['kind'] === 'hall' ? 2 : 1);
            }
        }
        foreach (self::GOODS as $good) {
            $total = array_sum($owed[$good]);
            if ($total === 0) {
                continue;
            }
            if ($this->bank[$good] >= $total) {
                foreach ($owed[$good] as $seat => $count) {
                    $this->players[$seat]['goods'][$good] += $count;
                    $this->bank[$good] -= $count;
                }
            } elseif (count($owed[$good]) === 1) {
                $seat = (int) array_key_first($owed[$good]);
                $paid = min($this->bank[$good], $owed[$good][$seat]);
                $this->players[$seat]['goods'][$good] += $paid;
                $this->bank[$good] -= $paid;
            }
        }
    }

    private function resolveFog(int $seat, int $hex, ?int $victim): void
    {
        $this->island->hexVertices($hex);
        if ($hex === $this->fogHex) {
            self::fail('invalid_fog', 'The fog must move to a different hex.');
        }
        $victims = $this->fogVictims($seat, $hex);
        if ($victims === []) {
            if ($victim !== null) {
                self::fail('invalid_victim', 'There is no eligible fog victim.');
            }
        } elseif ($victim === null || !in_array($victim, $victims, true)) {
            self::fail('invalid_victim', 'An eligible fog victim is required.');
        }
        $this->fogHex = $hex;
        if ($victim !== null) {
            $inventory = [];
            foreach (self::GOODS as $good) {
                array_push($inventory, ...array_fill(0, $this->players[$victim]['goods'][$good], $good));
            }
            $pick = $this->random->pick(count($inventory));
            if ($pick < 0 || $pick >= count($inventory)) {
                self::fail('invalid_randomizer', 'The randomizer returned an invalid choice.');
            }
            $good = $inventory[$pick];
            $this->players[$victim]['goods'][$good]--;
            $this->players[$seat]['goods'][$good]++;
        }
    }

    /** @return list<int> */
    private function fogVictims(int $seat, int $hex): array
    {
        $vertices = array_fill_keys($this->island->hexVertices($hex), true);
        $victims = [];
        foreach ($this->buildings as $building) {
            $other = $building['seat'];
            if ($other !== $seat && !$this->players[$other]['left'] && isset($vertices[$building['vertex']])
                && array_sum($this->players[$other]['goods']) > 0) {
                $victims[$other] = true;
            }
        }
        $result = array_map('intval', array_keys($victims));
        sort($result);
        return $result;
    }

    /** @param list<array{edge:int,seat:int}> $trails */
    private function assertCanBuildTrail(int $seat, int $edge, array $trails): void
    {
        $this->island->edgeVertices($edge);
        $ownCount = count(array_filter($trails, static fn (array $trail): bool => $trail['seat'] === $seat));
        if ($ownCount >= 14) {
            self::fail('supply_exhausted', 'No trails remain.');
        }
        foreach ($trails as $trail) {
            if ($trail['edge'] === $edge) {
                self::fail('occupied_edge', 'That edge already has a trail.');
            }
        }
        if (!in_array($edge, TrailNetwork::legalEdges($this->island, $seat, $trails, $this->buildings), true)) {
            self::fail('disconnected', 'The trail must connect to your unblocked network.');
        }
    }

    private function assertOpenBuildingVertex(int $vertex): void
    {
        $this->island->vertexEdges($vertex);
        if ($this->buildingIndexAt($vertex) !== null) {
            self::fail('occupied_vertex', 'That vertex already has a building.');
        }
        foreach ($this->island->vertexNeighbours($vertex) as $neighbour) {
            if ($this->buildingIndexAt($neighbour) !== null) {
                self::fail('neighbouring_building', 'Buildings may not occupy neighbouring vertices.');
            }
        }
    }

    private function refreshAwardsAndWinner(bool $longestBroken = false): void
    {
        $lengths = [];
        foreach ($this->players as $player) {
            if (!$player['left']) {
                $lengths[$player['seat']] = TrailNetwork::longest($this->island, $player['seat'], $this->trails, $this->buildings);
            }
        }
        $this->longestHolder = $this->awardHolder($lengths, 5, $this->longestHolder, $longestBroken);
        $lanterns = [];
        foreach ($this->players as $player) {
            if (!$player['left']) {
                $lanterns[$player['seat']] = $player['lanterns_played'];
            }
        }
        $this->lanternHolder = $this->awardHolder($lanterns, 3, $this->lanternHolder);
        $current = $this->turnSeat;
        if ($current !== null && !$this->players[$current]['left'] && $this->renown($current, true) >= 10) {
            $this->finish($current, 'renown');
        }
    }

    /** @param array<int,int> $values */
    private function awardHolder(array $values, int $minimum, ?int $holder, bool $holderBroken = false): ?int
    {
        if ($values === [] || max($values) < $minimum) {
            return null;
        }
        $maximum = max($values);
        $leaders = array_map('intval', array_keys(array_filter($values, static fn (int $value): bool => $value === $maximum)));
        if (!$holderBroken && $holder !== null && in_array($holder, $leaders, true)) {
            return $holder;
        }
        return count($leaders) === 1 ? $leaders[0] : null;
    }

    private function finish(int $winner, string $termination): void
    {
        $this->phase = 'finished';
        $this->winnerSeat = $winner;
        $this->termination = $termination;
        $this->turnSeat = null;
        $this->pendingDiscards = [];
        $this->trade = null;
    }

    private function renown(int $seat, bool $includeFestival): int
    {
        $score = 0;
        foreach ($this->buildings as $building) {
            if ($building['seat'] === $seat) {
                $score += $building['kind'] === 'hall' ? 2 : 1;
            }
        }
        if ($includeFestival) {
            foreach ($this->players[$seat]['tidings'] as $tiding) {
                if ($tiding['card'] === 'festival') {
                    $score++;
                }
            }
        }
        if ($this->longestHolder === $seat) {
            $score += 2;
        }
        if ($this->lanternHolder === $seat) {
            $score += 2;
        }
        return $score;
    }

    /** @return array<string,int> */
    private function ratesFor(int $seat): array
    {
        $rates = array_fill_keys(self::GOODS, 4);
        foreach ($this->buildings as $building) {
            if ($building['seat'] !== $seat) {
                continue;
            }
            $dock = $this->island->vertexDock($building['vertex']);
            if ($dock === null) {
                continue;
            }
            if ($dock['good'] === null) {
                foreach (self::GOODS as $good) {
                    $rates[$good] = min($rates[$good], 3);
                }
            } else {
                $rates[$dock['good']] = min($rates[$dock['good']], 2);
            }
        }
        return $rates;
    }

    /** @return array<string,mixed> */
    private function pendingView(): array
    {
        $discards = [];
        foreach ($this->pendingDiscards as $seat => $count) {
            $discards[] = ['seat' => (int) $seat, 'count' => $count];
        }
        $trade = null;
        if ($this->trade !== null) {
            $responses = [];
            foreach ($this->trade['responses'] as $seat => $status) {
                $responses[] = ['seat' => (int) $seat, 'status' => $status];
            }
            $trade = ['seat' => $this->trade['seat'], 'give' => $this->trade['give'], 'want' => $this->trade['want'], 'responses' => $responses];
        }
        return ['discards' => $discards, 'trade' => $trade];
    }

    /** @return array<string,mixed> */
    private function optionsFor(int $seat): array
    {
        $options = [
            'actions' => [],
            'trail_edges' => [],
            'cottage_vertices' => [],
            'hall_vertices' => [],
            'setup' => [],
            'fog_targets' => [],
            'playable_tidings' => [],
            'discard_count' => $this->pendingDiscards[$seat] ?? 0,
        ];
        if ($this->phase === 'finished' || $this->players[$seat]['left']) {
            return $options;
        }
        $options['actions'][] = 'leave';
        if ($this->phase === 'setup' && $this->turnSeat === $seat) {
            $options['actions'][] = 'setup_place';
            foreach ($this->island->toArray()['vertices'] as $vertex) {
                try {
                    $this->assertOpenBuildingVertex($vertex['id']);
                } catch (HearthmereRuleException) {
                    continue;
                }
                $edges = array_values(array_filter($this->island->vertexEdges($vertex['id']), fn (int $edge): bool => $this->trailAt($edge) === null));
                if ($edges !== []) {
                    $options['setup'][] = ['vertex' => $vertex['id'], 'edges' => $edges];
                }
            }
            return $options;
        }
        if ($this->phase === 'discard' && isset($this->pendingDiscards[$seat])) {
            $options['actions'][] = 'discard';
        }
        if ($this->phase === 'main' && $this->trade !== null && ($this->trade['responses'][$seat] ?? null) === 'waiting') {
            $options['actions'][] = 'respond_trade';
        }
        if ($this->turnSeat !== $seat) {
            return $options;
        }
        $options['playable_tidings'] = array_values(array_unique(array_map(
            static fn (array $card): string => $card['card'],
            array_filter($this->players[$seat]['tidings'], fn (array $card): bool => $this->cardPlayable($seat, $card)),
        )));
        if ($this->phase === 'roll') {
            $options['actions'][] = 'roll';
            if (in_array('trailblazers', $options['playable_tidings'], true)) {
                $options['trail_edges'] = TrailNetwork::legalEdges($this->island, $seat, $this->trails, $this->buildings);
            }
        } elseif ($this->phase === 'fog') {
            $options['actions'][] = 'move_fog';
        } elseif ($this->phase === 'main') {
            if ($this->pieceCount('trail', $seat) < 14) {
                $options['trail_edges'] = TrailNetwork::legalEdges($this->island, $seat, $this->trails, $this->buildings);
            }
            if ($this->pieceCount('cottage', $seat) < 5) {
                foreach ($this->island->toArray()['vertices'] as $vertex) {
                    try {
                        $this->assertOpenBuildingVertex($vertex['id']);
                    } catch (HearthmereRuleException) {
                        continue;
                    }
                    foreach ($this->island->vertexEdges($vertex['id']) as $edge) {
                        if (($this->trailAt($edge)['seat'] ?? null) === $seat) {
                            $options['cottage_vertices'][] = $vertex['id'];
                            break;
                        }
                    }
                }
            }
            if ($this->pieceCount('hall', $seat) < 4) {
                foreach ($this->buildings as $building) {
                    if ($building['seat'] === $seat && $building['kind'] === 'cottage') {
                        $options['hall_vertices'][] = $building['vertex'];
                    }
                }
            }
            if ($options['trail_edges'] !== [] && $this->canAfford($seat, self::COSTS['trail'])) {
                $options['actions'][] = 'build_trail';
            }
            if ($options['cottage_vertices'] !== [] && $this->canAfford($seat, self::COSTS['cottage'])) {
                $options['actions'][] = 'build_cottage';
            }
            if ($options['hall_vertices'] !== [] && $this->canAfford($seat, self::COSTS['hall'])) {
                $options['actions'][] = 'build_hall';
            }
            if ($this->deck !== [] && $this->canAfford($seat, self::COSTS['tiding'])) {
                $options['actions'][] = 'buy_tiding';
            }
            if ($this->canBankTrade($seat)) {
                $options['actions'][] = 'bank_trade';
            }
            $options['actions'][] = 'end_turn';
            if ($this->trade === null) {
                if (array_sum($this->players[$seat]['goods']) > 0) {
                    $options['actions'][] = 'offer_trade';
                }
            } else {
                $options['actions'][] = 'cancel_trade';
                if (in_array('accepted', $this->trade['responses'], true)) {
                    $options['actions'][] = 'confirm_trade';
                }
            }
        }
        if ($options['playable_tidings'] !== []) {
            $options['actions'][] = 'play_tiding';
        }
        if ($this->phase === 'fog' || in_array('lantern_watch', $options['playable_tidings'], true)) {
            foreach ($this->island->toArray()['hexes'] as $hex) {
                if ($hex['id'] !== $this->fogHex) {
                    $options['fog_targets'][] = ['hex' => $hex['id'], 'victims' => $this->fogVictims($seat, $hex['id'])];
                }
            }
        }
        return $options;
    }

    private function cardPlayable(int $seat, array $card): bool
    {
        if ($this->turnSeat !== $seat || !in_array($this->phase, ['roll', 'main'], true) || $this->tidingPlayed
            || $card['bought_turn'] === $this->turn || $card['card'] === 'festival') {
            return false;
        }
        if ($card['card'] === 'trailblazers') {
            return $this->pieceCount('trail', $seat) < 14
                && TrailNetwork::legalEdges($this->island, $seat, $this->trails, $this->buildings) !== [];
        }
        if ($card['card'] === 'bounty') {
            return array_sum($this->bank) >= 2;
        }
        return true;
    }

    private function canBankTrade(int $seat): bool
    {
        $rates = $this->ratesFor($seat);
        foreach (self::GOODS as $give) {
            if ($this->players[$seat]['goods'][$give] < $rates[$give]) {
                continue;
            }
            foreach (self::GOODS as $want) {
                if ($want !== $give && $this->bank[$want] > 0) {
                    return true;
                }
            }
        }
        return false;
    }

    /** @param array<string,int> $cost */
    private function payCost(int $seat, array $cost): void
    {
        if (!$this->canAfford($seat, $cost)) {
            self::fail('unaffordable', 'The action is unaffordable.');
        }
        $this->transferToBank($seat, $cost);
    }

    /** @param array<string,int> $goods */
    private function canAfford(int $seat, array $goods): bool
    {
        foreach (self::GOODS as $good) {
            if ($this->players[$seat]['goods'][$good] < ($goods[$good] ?? 0)) {
                return false;
            }
        }
        return true;
    }

    /** @param array<string,int> $goods */
    private function transferToBank(int $seat, array $goods): void
    {
        foreach (self::GOODS as $good) {
            $this->players[$seat]['goods'][$good] -= $goods[$good];
            $this->bank[$good] += $goods[$good];
        }
    }

    private function randomDiscard(int $seat, int $count): void
    {
        for ($i = 0; $i < $count; $i++) {
            $inventory = [];
            foreach (self::GOODS as $good) {
                array_push($inventory, ...array_fill(0, $this->players[$seat]['goods'][$good], $good));
            }
            if ($inventory === []) {
                break;
            }
            $pick = $this->random->pick(count($inventory));
            if ($pick < 0 || $pick >= count($inventory)) {
                self::fail('invalid_randomizer', 'The randomizer returned an invalid choice.');
            }
            $good = $inventory[$pick];
            $this->players[$seat]['goods'][$good]--;
            $this->bank[$good]++;
        }
    }

    private function pieceCount(string $kind, int $seat): int
    {
        if ($kind === 'trail') {
            return count(array_filter($this->trails, static fn (array $trail): bool => $trail['seat'] === $seat));
        }
        return count(array_filter($this->buildings, static fn (array $building): bool => $building['seat'] === $seat && $building['kind'] === $kind));
    }

    private function buildingIndexAt(int $vertex): ?int
    {
        foreach ($this->buildings as $index => $building) {
            if ($building['vertex'] === $vertex) {
                return $index;
            }
        }
        return null;
    }

    /** @return array{edge:int,seat:int}|null */
    private function trailAt(int $edge): ?array
    {
        foreach ($this->trails as $trail) {
            if ($trail['edge'] === $edge) {
                return $trail;
            }
        }
        return null;
    }

    private function assertTurn(int $seat, string $phase): void
    {
        $this->assertPresent($seat);
        if ($this->turnSeat !== $seat) {
            self::fail('not_your_turn', 'It is not this seat\'s turn.');
        }
        $this->assertPhase($phase);
    }

    private function assertPhase(string $phase): void
    {
        if ($this->phase !== $phase) {
            self::fail('wrong_phase', 'That action is not allowed in this phase.');
        }
    }

    private function assertSeat(int $seat): void
    {
        if ($seat < 0 || $seat >= $this->seatCount) {
            self::fail('unknown_seat', 'Unknown Hearthmere seat.');
        }
    }

    private function assertPresent(int $seat): void
    {
        $this->assertSeat($seat);
        if ($this->players[$seat]['left']) {
            self::fail('seat_left', 'That seat has left the game.');
        }
    }

    private function addLog(?int $seat, string $text): void
    {
        $this->log[] = ['seq' => count($this->log) + 1, 'seat' => $seat, 'text' => $text];
    }

    private function copyFrom(self $other): void
    {
        foreach (get_object_vars($other) as $property => $value) {
            if ($property !== 'random') {
                $this->{$property} = $value;
            }
        }
    }

    /** @return array<string,int> */
    private static function emptyGoods(): array
    {
        return array_fill_keys(self::GOODS, 0);
    }

    /** @return array<string,int> */
    private static function goodsMap(mixed $value, string $code): array
    {
        if (!is_array($value)) {
            self::fail($code, 'A goods map must contain all five goods.');
        }
        $keys = array_keys($value);
        sort($keys);
        $expected = self::GOODS;
        sort($expected);
        if ($keys !== $expected) {
            self::fail($code, 'A goods map must contain all five goods.');
        }
        $result = [];
        foreach (self::GOODS as $good) {
            if (!is_int($value[$good]) || $value[$good] < 0) {
                self::fail($code, 'Goods amounts must be non-negative integers.');
            }
            $result[$good] = $value[$good];
        }
        return $result;
    }

    private static function inputInt(array $input, string $key): int
    {
        if (!is_int($input[$key] ?? null)) {
            self::fail('invalid_input', "{$key} must be an integer.");
        }
        return $input[$key];
    }

    private static function inputNullableInt(array $input, string $key): ?int
    {
        if (!array_key_exists($key, $input) || ($input[$key] !== null && !is_int($input[$key]))) {
            self::fail('invalid_input', "{$key} must be an integer or null.");
        }
        return $input[$key];
    }

    private static function inputGood(array $input, string $key): string
    {
        if (!is_string($input[$key] ?? null) || !in_array($input[$key], self::GOODS, true)) {
            self::fail('invalid_good', "{$key} must name a good.");
        }
        return $input[$key];
    }

    /** @return array<string,mixed>|null */
    private static function stateTrade(mixed $value, int $seatCount): ?array
    {
        if ($value === null) {
            return null;
        }
        if (!is_array($value) || !is_int($value['seat'] ?? null) || $value['seat'] < 0 || $value['seat'] >= $seatCount
            || !is_array($value['responses'] ?? null)) {
            self::fail('invalid_state', 'The trade state is invalid.');
        }
        $responses = [];
        foreach ($value['responses'] as $seat => $status) {
            $seat = (int) $seat;
            if ($seat < 0 || $seat >= $seatCount || $seat === $value['seat']
                || !in_array($status, ['waiting', 'accepted', 'declined'], true)) {
                self::fail('invalid_state', 'A trade response is invalid.');
            }
            $responses[$seat] = $status;
        }
        return [
            'seat' => $value['seat'],
            'give' => self::goodsMap($value['give'] ?? null, 'invalid_state'),
            'want' => self::goodsMap($value['want'] ?? null, 'invalid_state'),
            'responses' => $responses,
        ];
    }

    /** @return list<array{edge:int,seat:int}> */
    private static function stateTrails(mixed $value, int $seatCount, Island $island): array
    {
        if (!is_array($value) || !array_is_list($value)) {
            self::fail('invalid_state', 'Trails must be a list.');
        }
        $result = [];
        $used = [];
        foreach ($value as $trail) {
            if (!is_array($trail) || !is_int($trail['edge'] ?? null) || !is_int($trail['seat'] ?? null)
                || $trail['seat'] < 0 || $trail['seat'] >= $seatCount || isset($used[$trail['edge']])) {
                self::fail('invalid_state', 'A trail is invalid.');
            }
            $island->edgeVertices($trail['edge']);
            $used[$trail['edge']] = true;
            $result[] = ['edge' => $trail['edge'], 'seat' => $trail['seat']];
        }
        return $result;
    }

    /** @return list<array{vertex:int,seat:int,kind:string}> */
    private static function stateBuildings(mixed $value, int $seatCount, Island $island): array
    {
        if (!is_array($value) || !array_is_list($value)) {
            self::fail('invalid_state', 'Buildings must be a list.');
        }
        $result = [];
        $used = [];
        foreach ($value as $building) {
            if (!is_array($building) || !is_int($building['vertex'] ?? null) || !is_int($building['seat'] ?? null)
                || $building['seat'] < 0 || $building['seat'] >= $seatCount
                || !in_array($building['kind'] ?? null, ['cottage', 'hall'], true) || isset($used[$building['vertex']])) {
                self::fail('invalid_state', 'A building is invalid.');
            }
            $island->vertexEdges($building['vertex']);
            $used[$building['vertex']] = true;
            $result[] = ['vertex' => $building['vertex'], 'seat' => $building['seat'], 'kind' => $building['kind']];
        }
        return $result;
    }

    private static function fail(string $code, string $message): never
    {
        throw new HearthmereRuleException($code, $message);
    }
}
