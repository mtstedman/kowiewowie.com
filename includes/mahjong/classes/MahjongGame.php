<?php

declare(strict_types=1);

namespace Wowie\Api\Mahjong;

final class MahjongGame
{
    /**
     * @param array<string, Hand> $hands
     * @param array<string, list<Tile>> $discards
     * @param null|array{seat:Seat,tile:Tile} $lastDiscard
     * @param array<string, null|array{claim:string,tile_ids:list<int>}> $claims
     * @param null|array{seat:string,points:int,fan:list<array{name:string,points:int}>} $score
     */
    private function __construct(
        private Wall $wall,
        private array $hands,
        private array $discards,
        private string $phase,
        private Seat $currentSeat,
        private int $turnNumber,
        private ?array $lastDiscard,
        private array $claims,
        private ?Seat $winner,
        private ?string $termination,
        private ?array $score,
        private readonly HandEvaluator $evaluator = new HandEvaluator(),
        private readonly Scorer $scorer = new Scorer(),
    ) {
    }

    public static function start(RandomSource $random): self
    {
        $tiles = self::tileSet();
        for ($index = count($tiles) - 1; $index > 0; $index--) {
            $swap = $random->int(0, $index);
            if ($swap < 0 || $swap > $index) {
                throw new \InvalidArgumentException('The random source returned an out-of-range value.');
            }
            [$tiles[$index], $tiles[$swap]] = [$tiles[$swap], $tiles[$index]];
        }
        $wall = new Wall($tiles);
        $hands = [];
        $discards = [];
        foreach (Seat::cases() as $seat) {
            $hands[$seat->value] = new Hand();
            $discards[$seat->value] = [];
        }
        for ($round = 0; $round < 13; $round++) {
            foreach (Seat::cases() as $seat) {
                $tile = $wall->draw();
                if ($tile === null) {
                    throw new \LogicException('The new wall was exhausted while dealing.');
                }
                $hands[$seat->value]->add($tile);
            }
        }
        $eastTile = $wall->draw();
        if ($eastTile === null) {
            throw new \LogicException('The new wall was exhausted while dealing East.');
        }
        $hands[Seat::East->value]->add($eastTile);
        return new self($wall, $hands, $discards, 'discard', Seat::East, 0, null, [], null, null, null);
    }

    /** @param array<string, mixed> $state */
    public static function fromState(array $state): self
    {
        try {
            if (!is_array($state['wall'] ?? null) || !is_array($state['hands'] ?? null)
                || !is_array($state['discards'] ?? null) || !is_string($state['phase'] ?? null)
                || !is_string($state['current_seat'] ?? null) || !is_int($state['turn_number'] ?? null)) {
                throw new \InvalidArgumentException('Required Mahjong state fields are missing.');
            }
            $phase = $state['phase'];
            if (!in_array($phase, ['discard', 'claim', 'finished'], true)) {
                throw new \InvalidArgumentException('Unknown Mahjong phase.');
            }
            if ($state['turn_number'] < 0) {
                throw new \InvalidArgumentException('The turn number cannot be negative.');
            }
            $wall = Wall::fromArray($state['wall']);
            $hands = [];
            $discards = [];
            foreach (Seat::cases() as $seat) {
                $handData = $state['hands'][$seat->value] ?? null;
                $discardData = $state['discards'][$seat->value] ?? null;
                if (!is_array($handData) || !is_array($discardData)) {
                    throw new \InvalidArgumentException('Every seat requires hand and discard state.');
                }
                $hands[$seat->value] = Hand::fromArray($handData);
                $discards[$seat->value] = array_map(static function (mixed $tile): Tile {
                    if (!is_array($tile)) {
                        throw new \InvalidArgumentException('Invalid discarded tile state.');
                    }
                    return Tile::fromArray($tile);
                }, array_values($discardData));
            }

            $lastDiscard = null;
            if (($state['last_discard'] ?? null) !== null) {
                if (!is_array($state['last_discard']) || !is_string($state['last_discard']['seat'] ?? null)
                    || !is_array($state['last_discard']['tile'] ?? null)) {
                    throw new \InvalidArgumentException('Invalid last discard state.');
                }
                $lastDiscard = [
                    'seat' => Seat::from($state['last_discard']['seat']),
                    'tile' => Tile::fromArray($state['last_discard']['tile']),
                ];
                $seatDiscards = $discards[$lastDiscard['seat']->value];
                $last = $seatDiscards === [] ? null : $seatDiscards[count($seatDiscards) - 1];
                if ($last === null || $last->id !== $lastDiscard['tile']->id) {
                    throw new \InvalidArgumentException('The last discard does not match the discard pile.');
                }
            }

            $claims = [];
            $claimData = $state['claims'] ?? [];
            if (!is_array($claimData)) {
                throw new \InvalidArgumentException('Invalid claim state.');
            }
            foreach ($claimData as $seatValue => $claim) {
                $seat = Seat::from((string) $seatValue);
                if ($claim === null) {
                    $claims[$seat->value] = null;
                    continue;
                }
                if (!is_array($claim) || !is_string($claim['claim'] ?? null) || !is_array($claim['tile_ids'] ?? null)) {
                    throw new \InvalidArgumentException('Invalid claim response state.');
                }
                $ids = array_values($claim['tile_ids']);
                if (array_filter($ids, static fn (mixed $id): bool => !is_int($id)) !== []) {
                    throw new \InvalidArgumentException('Claim tile ids must be integers.');
                }
                $claims[$seat->value] = ['claim' => $claim['claim'], 'tile_ids' => $ids];
            }

            $winner = ($state['winner'] ?? null) === null ? null : Seat::from((string) $state['winner']);
            $termination = ($state['termination'] ?? null) === null ? null : (string) $state['termination'];
            $score = $state['score'] ?? null;
            if ($score !== null && (!is_array($score) || !is_string($score['seat'] ?? null)
                || !is_int($score['points'] ?? null) || !is_array($score['fan'] ?? null))) {
                throw new \InvalidArgumentException('Invalid score state.');
            }
            if (($phase === 'finished') !== ($termination !== null)) {
                throw new \InvalidArgumentException('Finished state fields are inconsistent.');
            }
            if ($termination !== null && !in_array($termination, ['win', 'wall_exhausted', 'resign'], true)) {
                throw new \InvalidArgumentException('Unknown Mahjong termination.');
            }
            if ($phase !== 'finished' && ($winner !== null || $score !== null)) {
                throw new \InvalidArgumentException('An active game cannot contain winner fields.');
            }
            if ($termination === 'wall_exhausted' && ($winner !== null || $score !== null)) {
                throw new \InvalidArgumentException('Wall exhaustion cannot have a winner.');
            }
            if (in_array($termination, ['win', 'resign'], true) && $winner === null) {
                throw new \InvalidArgumentException('A decisive finish requires a winner.');
            }
            if ($termination === 'win' && ($score === null || $score['seat'] !== $winner?->value)) {
                throw new \InvalidArgumentException('A win requires a matching score.');
            }
            if ($termination !== 'win' && $score !== null) {
                throw new \InvalidArgumentException('Only a win may contain a score.');
            }
            if ($phase === 'claim' && ($lastDiscard === null || $claims === [])) {
                throw new \InvalidArgumentException('A claim phase requires a discard and eligible claimants.');
            }
            if ($phase !== 'claim' && $claims !== []) {
                throw new \InvalidArgumentException('Only a claim phase may contain claims.');
            }

            $game = new self(
                $wall,
                $hands,
                $discards,
                $phase,
                Seat::from($state['current_seat']),
                $state['turn_number'],
                $lastDiscard,
                $claims,
                $winner,
                $termination,
                $score,
            );
            $game->assertUniqueTiles();
            return $game;
        } catch (MahjongRuleException $error) {
            throw $error;
        } catch (\Throwable $error) {
            throw new MahjongRuleException('invalid_state', 'The Mahjong state is malformed.', previous: $error);
        }
    }

    /** @return array<string, mixed> */
    public function toState(): array
    {
        $hands = [];
        $discards = [];
        foreach (Seat::cases() as $seat) {
            $hands[$seat->value] = $this->hands[$seat->value]->toArray();
            $discards[$seat->value] = array_map(static fn (Tile $tile): array => $tile->toArray(), $this->discards[$seat->value]);
        }
        $claims = [];
        foreach ($this->claims as $seat => $claim) {
            $claims[$seat] = $claim;
        }
        return [
            'wall' => $this->wall->toArray(),
            'hands' => $hands,
            'discards' => $discards,
            'phase' => $this->phase,
            'current_seat' => $this->currentSeat->value,
            'turn_number' => $this->turnNumber,
            'last_discard' => $this->lastDiscard === null ? null : [
                'seat' => $this->lastDiscard['seat']->value,
                'tile' => $this->lastDiscard['tile']->toArray(),
            ],
            'claims' => $claims,
            'winner' => $this->winner?->value,
            'termination' => $this->termination,
            'score' => $this->score,
        ];
    }

    /** @param array<string, mixed> $action */
    public function applyAction(Seat $seat, array $action): void
    {
        if ($this->isFinished()) {
            throw new MahjongRuleException('game_finished', 'The game is already finished.');
        }
        $type = $action['type'] ?? null;
        if (!is_string($type)) {
            throw new MahjongRuleException('invalid_action', 'An action type is required.');
        }
        if ($type === 'resign') {
            $this->finish($seat->next(), 'resign', null);
            return;
        }
        if ($this->phase === 'discard') {
            if ($seat !== $this->currentSeat) {
                throw new MahjongRuleException('not_your_turn', 'It is not this player\'s turn.');
            }
            match ($type) {
                'discard' => $this->discard($seat, $action),
                'declare_kong' => $this->declareKong($seat, $action),
                'declare_win' => $this->declareWin($seat),
                default => throw new MahjongRuleException('wrong_phase', 'That action is not available in the discard phase.'),
            };
            return;
        }
        if ($this->phase !== 'claim') {
            throw new MahjongRuleException('wrong_phase', 'That action is not available in the current phase.');
        }
        if (!in_array($type, ['claim', 'pass'], true)) {
            throw new MahjongRuleException('wrong_phase', 'Only claims and passes are available in the claim phase.');
        }
        if (!array_key_exists($seat->value, $this->claims) || $this->claims[$seat->value] !== null) {
            throw new MahjongRuleException('illegal_claim', 'This seat is not awaiting a claim response.');
        }
        if ($type === 'pass') {
            $this->claims[$seat->value] = ['claim' => 'pass', 'tile_ids' => []];
        } elseif ($type === 'claim') {
            $this->recordClaim($seat, $action);
        } else {
            throw new MahjongRuleException('wrong_phase', 'Only claims and passes are available in the claim phase.');
        }
        $this->resolveClaimsIfReady();
    }

    /** @return list<array<string, mixed>> */
    public function legalActions(Seat $seat): array
    {
        if ($this->isFinished()) {
            return [];
        }
        if ($this->phase === 'discard') {
            if ($seat !== $this->currentSeat) {
                return [['type' => 'resign']];
            }
            $actions = [];
            foreach ($this->hands[$seat->value]->tiles() as $tile) {
                $actions[] = ['type' => 'discard', 'tile_id' => $tile->id];
            }
            foreach ($this->kongCandidates($seat) as $tileId) {
                $actions[] = ['type' => 'declare_kong', 'tile_id' => $tileId];
            }
            if ($this->evaluator->isWinning($this->hands[$seat->value])) {
                $actions[] = ['type' => 'declare_win'];
            }
            $actions[] = ['type' => 'resign'];
            return $actions;
        }
        if ($this->phase === 'claim' && array_key_exists($seat->value, $this->claims) && $this->claims[$seat->value] === null) {
            $actions = $this->claimActions($seat);
            $actions[] = ['type' => 'pass'];
            $actions[] = ['type' => 'resign'];
            return $actions;
        }
        return [['type' => 'resign']];
    }

    /** @return array<string, mixed> */
    public function viewFor(?Seat $viewer): array
    {
        $seats = [];
        foreach (Seat::cases() as $seat) {
            $melds = [];
            foreach ($this->hands[$seat->value]->melds() as $meld) {
                $hidden = $meld->concealed && $viewer !== $seat;
                $melds[] = [
                    'type' => $meld->type->value,
                    'concealed' => $meld->concealed,
                    'tiles' => $hidden
                        ? array_fill(0, count($meld->tiles), null)
                        : array_map(static fn (Tile $tile): array => $tile->toArray(), $meld->tiles),
                ];
            }
            $seats[] = [
                'seat' => $seat->value,
                'hand_count' => $this->hands[$seat->value]->count(),
                'melds' => $melds,
                'discards' => array_map(static fn (Tile $tile): array => $tile->toArray(), $this->discards[$seat->value]),
                'awaiting_claim' => $this->phase === 'claim'
                    && array_key_exists($seat->value, $this->claims)
                    && $this->claims[$seat->value] === null,
            ];
        }
        return [
            'phase' => $this->phase,
            'current_seat' => $this->currentSeat->value,
            'dealer' => Seat::East->value,
            'turn_number' => $this->turnNumber,
            'wall_remaining' => $this->wall->remaining(),
            'last_discard' => $this->lastDiscard === null ? null : [
                'seat' => $this->lastDiscard['seat']->value,
                'tile' => $this->lastDiscard['tile']->toArray(),
            ],
            'seats' => $seats,
            'hand' => $viewer === null ? [] : array_map(
                static fn (Tile $tile): array => $tile->toArray(),
                $this->hands[$viewer->value]->tiles(),
            ),
            'legal_actions' => $viewer === null ? [] : $this->legalActions($viewer),
            'winner_seat' => $this->winner?->value,
            'termination' => $this->termination,
            'score' => $this->score,
        ];
    }

    public function phase(): string
    {
        return $this->phase;
    }

    public function currentSeat(): Seat
    {
        return $this->currentSeat;
    }

    public function turnNumber(): int
    {
        return $this->turnNumber;
    }

    public function isFinished(): bool
    {
        return $this->phase === 'finished';
    }

    public function winner(): ?Seat
    {
        return $this->winner;
    }

    public function termination(): ?string
    {
        return $this->termination;
    }

    /** @param array<string, mixed> $action */
    private function discard(Seat $seat, array $action): void
    {
        $tileId = $action['tile_id'] ?? null;
        if (!is_int($tileId) || $this->hands[$seat->value]->tile($tileId) === null) {
            throw new MahjongRuleException('illegal_discard', 'The selected tile is not in this hand.');
        }
        $tile = $this->hands[$seat->value]->remove($tileId);
        $this->discards[$seat->value][] = $tile;
        $this->lastDiscard = ['seat' => $seat, 'tile' => $tile];
        $this->turnNumber++;
        $this->claims = [];
        foreach (Seat::cases() as $claimant) {
            if ($claimant !== $seat && $this->claimActions($claimant) !== []) {
                $this->claims[$claimant->value] = null;
            }
        }
        if ($this->claims === []) {
            $this->advanceAfterDiscard();
            return;
        }
        $this->phase = 'claim';
    }

    /** @param array<string, mixed> $action */
    private function declareKong(Seat $seat, array $action): void
    {
        $tileId = $action['tile_id'] ?? null;
        $tile = is_int($tileId) ? $this->hands[$seat->value]->tile($tileId) : null;
        if ($tile === null) {
            throw new MahjongRuleException('illegal_kong', 'The selected kong tile is not in this hand.');
        }
        $hand = $this->hands[$seat->value];
        $matching = $hand->matching($tile->code());
        if (count($matching) === 4) {
            $tiles = $hand->removeMany(array_map(static fn (Tile $match): int => $match->id, $matching));
            $hand->addMeld(new Meld(MeldType::Kong, $tiles, true));
            $this->drawReplacement($seat);
            return;
        }
        foreach ($hand->melds() as $index => $meld) {
            if ($meld->type === MeldType::Pung && $meld->tiles[0]->code() === $tile->code()) {
                $added = $hand->remove($tile->id);
                $hand->replaceMeld($index, new Meld(MeldType::Kong, [...$meld->tiles, $added], false));
                $this->drawReplacement($seat);
                return;
            }
        }
        throw new MahjongRuleException('illegal_kong', 'The selected tile does not complete a kong.');
    }

    private function declareWin(Seat $seat): void
    {
        $hand = $this->hands[$seat->value];
        if (!$this->evaluator->isWinning($hand)) {
            throw new MahjongRuleException('illegal_win', 'This hand is not a winning hand.');
        }
        $scored = $this->scorer->score($hand, $seat, true);
        $this->finish($seat, 'win', ['seat' => $seat->value, ...$scored]);
    }

    /** @param array<string, mixed> $action */
    private function recordClaim(Seat $seat, array $action): void
    {
        $claim = $action['claim'] ?? null;
        $tileIds = $action['tile_ids'] ?? null;
        if (!is_string($claim) || !is_array($tileIds)
            || array_filter($tileIds, static fn (mixed $id): bool => !is_int($id)) !== []) {
            throw new MahjongRuleException('illegal_claim', 'The claim payload is invalid.');
        }
        $tileIds = array_values($tileIds);
        sort($tileIds);
        foreach ($this->claimActions($seat) as $legal) {
            $legalIds = $legal['tile_ids'];
            sort($legalIds);
            if ($legal['claim'] === $claim && $legalIds === $tileIds) {
                $this->claims[$seat->value] = ['claim' => $claim, 'tile_ids' => $tileIds];
                return;
            }
        }
        throw new MahjongRuleException('illegal_claim', 'The requested claim is not legal.');
    }

    private function resolveClaimsIfReady(): void
    {
        if (in_array(null, $this->claims, true)) {
            return;
        }
        $candidates = [];
        foreach ($this->claims as $seatValue => $claim) {
            if ($claim === null || $claim['claim'] === 'pass') {
                continue;
            }
            $seat = Seat::from($seatValue);
            $priority = match ($claim['claim']) {
                'win' => 1,
                'kong', 'pung' => 2,
                'chow' => 3,
                default => 99,
            };
            $candidates[] = ['seat' => $seat, 'claim' => $claim, 'priority' => $priority];
        }
        if ($candidates === []) {
            $this->claims = [];
            $this->advanceAfterDiscard();
            return;
        }
        $discarder = $this->lastDiscard['seat'] ?? throw new \LogicException('Claim resolution requires a discard.');
        usort($candidates, static fn (array $a, array $b): int => [$a['priority'], $a['seat']->distanceFrom($discarder)] <=> [$b['priority'], $b['seat']->distanceFrom($discarder)]);
        $selected = $candidates[0];
        $seat = $selected['seat'];
        $claim = $selected['claim'];
        $discard = $this->lastDiscard['tile'];
        if ($claim['claim'] === 'win') {
            $hand = $this->hands[$seat->value];
            $scored = $this->scorer->score($hand, $seat, false, Seat::East, $discard);
            $this->finish($seat, 'win', ['seat' => $seat->value, ...$scored]);
            return;
        }
        $tiles = $this->hands[$seat->value]->removeMany($claim['tile_ids']);
        $tiles[] = $discard;
        usort($tiles, static fn (Tile $a, Tile $b): int => [$a->code(), $a->id] <=> [$b->code(), $b->id]);
        $type = MeldType::from($claim['claim']);
        $this->hands[$seat->value]->addMeld(new Meld($type, $tiles, false));
        $discardPile = &$this->discards[$discarder->value];
        array_pop($discardPile);
        unset($discardPile);
        $this->lastDiscard = null;
        $this->claims = [];
        $this->currentSeat = $seat;
        $this->phase = 'discard';
        if ($type === MeldType::Kong) {
            $this->drawReplacement($seat);
        }
    }

    /** @return list<array{type:string,claim:string,tile_ids:list<int>}> */
    private function claimActions(Seat $seat): array
    {
        if ($this->lastDiscard === null || $seat === $this->lastDiscard['seat']) {
            return [];
        }
        $discard = $this->lastDiscard['tile'];
        $hand = $this->hands[$seat->value];
        $actions = [];
        if ($this->evaluator->isWinning($hand, $discard)) {
            $actions[] = ['type' => 'claim', 'claim' => 'win', 'tile_ids' => []];
        }
        $matching = $hand->matching($discard->code());
        foreach (self::combinations($matching, 3) as $tiles) {
            $actions[] = ['type' => 'claim', 'claim' => 'kong', 'tile_ids' => array_map(static fn (Tile $tile): int => $tile->id, $tiles)];
        }
        foreach (self::combinations($matching, 2) as $tiles) {
            $actions[] = ['type' => 'claim', 'claim' => 'pung', 'tile_ids' => array_map(static fn (Tile $tile): int => $tile->id, $tiles)];
        }
        if ($seat === $this->lastDiscard['seat']->next() && $discard->suit->isNumbered() && is_int($discard->rank)) {
            for ($start = $discard->rank - 2; $start <= $discard->rank; $start++) {
                if ($start < 1 || $start > 7) {
                    continue;
                }
                $needed = [];
                foreach ([$start, $start + 1, $start + 2] as $rank) {
                    if ($rank !== $discard->rank) {
                        $needed[] = $hand->matching($discard->suit->value . '-' . $rank);
                    }
                }
                if ($needed[0] === [] || $needed[1] === []) {
                    continue;
                }
                foreach ($needed[0] as $first) {
                    foreach ($needed[1] as $second) {
                        $actions[] = ['type' => 'claim', 'claim' => 'chow', 'tile_ids' => [$first->id, $second->id]];
                    }
                }
            }
        }
        return $actions;
    }

    /** @return list<int> */
    private function kongCandidates(Seat $seat): array
    {
        $hand = $this->hands[$seat->value];
        $byCode = [];
        foreach ($hand->tiles() as $tile) {
            $byCode[$tile->code()][] = $tile;
        }
        $ids = [];
        foreach ($byCode as $tiles) {
            if (count($tiles) === 4) {
                $ids[] = $tiles[0]->id;
            }
        }
        foreach ($hand->melds() as $meld) {
            if ($meld->type === MeldType::Pung) {
                $matching = $hand->matching($meld->tiles[0]->code());
                if ($matching !== []) {
                    $ids[] = $matching[0]->id;
                }
            }
        }
        return $ids;
    }

    private function advanceAfterDiscard(): void
    {
        $discarder = $this->lastDiscard['seat'] ?? $this->currentSeat;
        $this->currentSeat = $discarder->next();
        $this->phase = 'discard';
        $this->claims = [];
        $tile = $this->wall->draw();
        if ($tile === null) {
            $this->finish(null, 'wall_exhausted', null);
            return;
        }
        $this->hands[$this->currentSeat->value]->add($tile);
    }

    private function drawReplacement(Seat $seat): void
    {
        $tile = $this->wall->draw();
        if ($tile === null) {
            $this->finish(null, 'wall_exhausted', null);
            return;
        }
        $this->hands[$seat->value]->add($tile);
    }

    /** @param null|array{seat:string,points:int,fan:list<array{name:string,points:int}>} $score */
    private function finish(?Seat $winner, string $termination, ?array $score): void
    {
        $this->winner = $winner;
        $this->termination = $termination;
        $this->score = $score;
        $this->phase = 'finished';
        $this->claims = [];
    }

    private function assertUniqueTiles(): void
    {
        $seen = [];
        $visit = static function (Tile $tile) use (&$seen): void {
            if (isset($seen[$tile->id])) {
                throw new \InvalidArgumentException('A tile id appears more than once in the state.');
            }
            $seen[$tile->id] = true;
        };
        foreach ($this->wall->tiles() as $tile) {
            $visit($tile);
        }
        foreach (Seat::cases() as $seat) {
            foreach ($this->hands[$seat->value]->tiles() as $tile) {
                $visit($tile);
            }
            foreach ($this->hands[$seat->value]->melds() as $meld) {
                foreach ($meld->tiles as $tile) {
                    $visit($tile);
                }
            }
            foreach ($this->discards[$seat->value] as $tile) {
                $visit($tile);
            }
        }
    }

    /** @return list<Tile> */
    private static function tileSet(): array
    {
        $definitions = [];
        foreach ([Suit::Dots, Suit::Bamboo, Suit::Characters] as $suit) {
            for ($rank = 1; $rank <= 9; $rank++) {
                $definitions[] = [$suit, $rank];
            }
        }
        foreach (['east', 'south', 'west', 'north'] as $rank) {
            $definitions[] = [Suit::Wind, $rank];
        }
        foreach (['red', 'green', 'white'] as $rank) {
            $definitions[] = [Suit::Dragon, $rank];
        }
        $tiles = [];
        $id = 0;
        foreach ($definitions as [$suit, $rank]) {
            for ($copy = 0; $copy < 4; $copy++) {
                $tiles[] = new Tile($id++, $suit, $rank);
            }
        }
        return $tiles;
    }

    /** @param list<Tile> $tiles @return list<list<Tile>> */
    private static function combinations(array $tiles, int $size): array
    {
        if ($size === 0) {
            return [[]];
        }
        $result = [];
        for ($index = 0; $index <= count($tiles) - $size; $index++) {
            $head = $tiles[$index];
            foreach (self::combinations(array_slice($tiles, $index + 1), $size - 1) as $tail) {
                $result[] = [$head, ...$tail];
            }
        }
        return $result;
    }
}
