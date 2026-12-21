<?php

declare(strict_types=1);

namespace Wowie\Api\Clue;

final class ClueGame
{
    /** @param array<int, Detective> $detectives
     *  @param list<int> $turnOrder
     *  @param array<string, string> $tokens
     *  @param array<string, string> $weapons
     *  @param array<string, mixed>|null $pending
     *  @param list<array<string, mixed>> $log
     */
    private function __construct(
        private Mansion $mansion,
        private Randomizer $randomizer,
        private array $detectives,
        private CaseFile $caseFile,
        private array $turnOrder,
        private array $tokens,
        private array $weapons,
        private string $phase,
        private ?int $turnSeat,
        private int $turnNumber,
        private ?array $dice,
        private ?array $pending,
        private array $log,
        private ?int $winnerSeat,
        private ?string $termination,
    ) {
    }

    /** @param array<int, Suspect> $suspectsBySeat */
    public static function start(array $suspectsBySeat, Mansion $mansion, Randomizer $randomizer): self
    {
        if (count($suspectsBySeat) < 3 || count($suspectsBySeat) > 6) {
            throw new \InvalidArgumentException('Clue requires between three and six seats.');
        }

        $detectives = [];
        $usedSuspects = [];
        foreach ($suspectsBySeat as $seat => $suspect) {
            if (!is_int($seat) || !$suspect instanceof Suspect) {
                throw new \InvalidArgumentException('Seats must map integer seat numbers to suspects.');
            }
            if (isset($usedSuspects[$suspect->value])) {
                throw new \InvalidArgumentException('Each detective must use a different suspect.');
            }
            $usedSuspects[$suspect->value] = true;
            $detectives[$seat] = new Detective($seat, $suspect);
        }

        $suspectRanks = [];
        foreach (Suspect::cases() as $rank => $suspect) {
            $suspectRanks[$suspect->value] = $rank;
        }
        $turnOrder = array_keys($detectives);
        usort(
            $turnOrder,
            static fn (int $left, int $right): int => $suspectRanks[$detectives[$left]->suspect->value]
                <=> $suspectRanks[$detectives[$right]->suspect->value],
        );

        $shuffledSuspects = array_values($randomizer->shuffle(Suspect::cases()));
        $shuffledWeapons = array_values($randomizer->shuffle(Weapon::cases()));
        $shuffledRooms = array_values($randomizer->shuffle(Room::cases()));
        $caseFile = new CaseFile($shuffledSuspects[0], $shuffledWeapons[0], $shuffledRooms[0]);

        $deck = [
            ...array_slice($shuffledSuspects, 1),
            ...array_slice($shuffledWeapons, 1),
            ...array_slice($shuffledRooms, 1),
        ];
        $deck = array_values($randomizer->shuffle($deck));
        foreach ($deck as $index => $card) {
            $detectives[$turnOrder[$index % count($turnOrder)]]->addCard($card);
        }

        $tokens = [];
        foreach (Suspect::cases() as $suspect) {
            $tokens[$suspect->value] = Mansion::startSquare($suspect);
        }

        $weaponRooms = array_values($randomizer->shuffle(Room::cases()));
        $weapons = [];
        foreach (Weapon::cases() as $index => $weapon) {
            $weapons[$weapon->value] = $weaponRooms[$index]->value;
        }

        return new self(
            $mansion,
            $randomizer,
            $detectives,
            $caseFile,
            $turnOrder,
            $tokens,
            $weapons,
            'start',
            $turnOrder[0],
            1,
            null,
            null,
            [],
            null,
            null,
        );
    }

    /** @param array<string, mixed> $state */
    public static function fromState(array $state, Mansion $mansion, Randomizer $randomizer): self
    {
        $detectives = [];
        foreach (is_array($state['detectives'] ?? null) ? $state['detectives'] : [] as $detectiveState) {
            if (!is_array($detectiveState)) {
                continue;
            }
            $detective = Detective::fromState($detectiveState);
            $detectives[$detective->seat] = $detective;
        }

        $turnOrder = array_map('intval', is_array($state['turn_order'] ?? null) ? $state['turn_order'] : []);
        $tokens = [];
        foreach (is_array($state['tokens'] ?? null) ? $state['tokens'] : [] as $suspect => $location) {
            $tokens[(string) $suspect] = (string) $location;
        }
        $weapons = [];
        foreach (is_array($state['weapons'] ?? null) ? $state['weapons'] : [] as $weapon => $room) {
            $weapons[(string) $weapon] = (string) $room;
        }
        $log = [];
        foreach (is_array($state['log'] ?? null) ? $state['log'] : [] as $entry) {
            if (is_array($entry)) {
                $log[] = $entry;
            }
        }

        return new self(
            $mansion,
            $randomizer,
            $detectives,
            CaseFile::fromState(is_array($state['case_file'] ?? null) ? $state['case_file'] : []),
            $turnOrder,
            $tokens,
            $weapons,
            (string) ($state['phase'] ?? 'start'),
            ($state['turn_seat'] ?? null) === null ? null : (int) $state['turn_seat'],
            (int) ($state['turn_number'] ?? 1),
            is_array($state['dice'] ?? null) ? array_map('intval', $state['dice']) : null,
            is_array($state['pending'] ?? null) ? $state['pending'] : null,
            $log,
            ($state['winner_seat'] ?? null) === null ? null : (int) $state['winner_seat'],
            ($state['termination'] ?? null) === null ? null : (string) $state['termination'],
        );
    }

    /** @return array<string, mixed> */
    public function toState(): array
    {
        return [
            'detectives' => array_map(
                fn (int $seat): array => $this->detectives[$seat]->toState(),
                $this->turnOrder,
            ),
            'case_file' => $this->caseFile->toState(),
            'turn_order' => $this->turnOrder,
            'tokens' => $this->tokens,
            'weapons' => $this->weapons,
            'phase' => $this->phase,
            'turn_seat' => $this->turnSeat,
            'turn_number' => $this->turnNumber,
            'dice' => $this->dice,
            'pending' => $this->pending,
            'log' => $this->log,
            'winner_seat' => $this->winnerSeat,
            'termination' => $this->termination,
        ];
    }

    public function roll(int $seat): void
    {
        $this->assertTurn($seat);
        $this->assertPhase('start');

        $this->dice = [$this->randomizer->rollDie(), $this->randomizer->rollDie()];
        $this->phase = 'move';
        $this->addLog('roll', $seat, ['dice' => $this->dice]);
    }

    public function moveTo(int $seat, string $destination): void
    {
        $detective = $this->assertTurn($seat);
        $this->assertPhase('move');

        if (!in_array($destination, $this->destinationsFor($detective), true)) {
            throw new ClueRuleException('unreachable_destination', 'That destination cannot be reached by this roll.');
        }

        $this->tokens[$detective->suspect->value] = $destination;
        $this->phase = Room::tryFrom($destination) === null ? 'end' : 'suggest';
        $this->addLog('move', $seat, ['to' => $destination]);
    }

    public function takePassage(int $seat): void
    {
        $detective = $this->assertTurn($seat);
        $this->assertPhase('start');

        $room = Room::tryFrom($this->tokens[$detective->suspect->value] ?? '');
        $destination = $room?->secretPassage();
        if ($destination === null) {
            throw new ClueRuleException('no_passage', 'There is no secret passage from this location.');
        }

        $this->tokens[$detective->suspect->value] = $destination->value;
        $this->phase = 'suggest';
        $this->addLog('passage', $seat, ['to' => $destination->value]);
    }

    public function suggest(int $seat, Suspect $suspect, Weapon $weapon): void
    {
        $detective = $this->assertTurn($seat);
        $allowed = $this->phase === 'suggest'
            || ($this->phase === 'start' && $detective->isSummoned());
        if (!$allowed) {
            throw new ClueRuleException('suggestion_unavailable', 'A suggestion is not available now.');
        }

        $room = Room::tryFrom($this->tokens[$detective->suspect->value] ?? '');
        if ($room === null) {
            throw new ClueRuleException('suggestion_unavailable', 'Suggestions can only be made from a room.');
        }

        $priorLocation = $this->tokens[$suspect->value] ?? null;
        $this->tokens[$suspect->value] = $room->value;
        $this->weapons[$weapon->value] = $room->value;
        foreach ($this->detectives as $other) {
            if ($other->suspect === $suspect && $other->seat !== $seat && $priorLocation !== $room->value) {
                $other->summon();
                break;
            }
        }

        $this->addLog('suggest', $seat, [
            'suspect' => $suspect->value,
            'weapon' => $weapon->value,
            'room' => $room->value,
        ]);
        $this->beginDisproof($seat, $suspect, $weapon, $room);
    }

    public function showCard(int $seat, string $cardId): void
    {
        $this->assertNotFinished();
        $this->assertPhase('disprove');
        if ($this->pending === null || (int) $this->pending['responder_seat'] !== $seat) {
            throw new ClueRuleException('not_your_turn', 'It is not this detective\'s turn to show a card.');
        }

        $detective = $this->detectives[$seat] ?? null;
        if ($detective === null || !in_array($cardId, $this->pendingMatches($detective), true)) {
            throw new ClueRuleException('card_not_matching', 'That card does not match the suggestion.');
        }

        $this->addLog('show', $seat, [
            'to_seat' => (int) $this->pending['suggester_seat'],
            'card' => $cardId,
        ]);
        $this->pending = null;
        $this->phase = 'end';
    }

    public function accuse(int $seat, Suspect $suspect, Weapon $weapon, Room $room): void
    {
        $detective = $this->assertTurn($seat);
        if ($this->phase === 'disprove') {
            throw new ClueRuleException('wrong_phase', 'An accusation cannot interrupt a disproof.');
        }

        $correct = $this->caseFile->matches($suspect, $weapon, $room);
        $this->addLog('accuse', $seat, [
            'suspect' => $suspect->value,
            'weapon' => $weapon->value,
            'room' => $room->value,
            'correct' => $correct,
        ]);
        if ($correct) {
            $this->finish($seat, 'solved');
            return;
        }

        $detective->eliminate();
        $this->moveInactiveTokenFromDoor($detective);
        if (!$this->finishForLastDetective()) {
            $this->advanceTurn();
        }
    }

    public function endTurn(int $seat): void
    {
        $this->assertTurn($seat);
        if (!in_array($this->phase, ['move', 'suggest', 'end'], true)) {
            throw new ClueRuleException('wrong_phase', 'The turn cannot end in this phase.');
        }

        $this->advanceTurn();
    }

    public function leave(int $seat): void
    {
        $this->assertNotFinished();
        $detective = $this->detectives[$seat] ?? null;
        if ($detective === null) {
            throw new \InvalidArgumentException('Unknown Clue seat.');
        }
        if ($detective->status() === Detective::LEFT) {
            return;
        }

        $wasTurn = $this->turnSeat === $seat;
        $wasResponder = $this->phase === 'disprove'
            && $this->pending !== null
            && (int) $this->pending['responder_seat'] === $seat;
        $wasSuggester = $this->phase === 'disprove'
            && $this->pending !== null
            && (int) $this->pending['suggester_seat'] === $seat;

        $detective->leave();
        $this->moveInactiveTokenFromDoor($detective);
        $this->addLog('leave', $seat);

        if ($this->finishForLastDetective()) {
            return;
        }
        if ($wasResponder && $this->pending !== null) {
            $matches = $this->pendingMatches($detective);
            $shuffled = array_values($this->randomizer->shuffle($matches));
            $this->addLog('show', $seat, [
                'to_seat' => (int) $this->pending['suggester_seat'],
                'card' => $shuffled[0],
            ]);
            $this->pending = null;
            $this->phase = 'end';
            return;
        }
        if ($wasSuggester) {
            $this->pending = null;
            $this->advanceTurn();
            return;
        }
        if ($wasTurn) {
            $this->advanceTurn();
        }
    }

    public function turnSeat(): ?int
    {
        return $this->turnSeat;
    }

    public function isFinished(): bool
    {
        return $this->termination !== null;
    }

    public function winnerSeat(): ?int
    {
        return $this->winnerSeat;
    }

    public function termination(): ?string
    {
        return $this->termination;
    }

    /** @return array<string, mixed> */
    public function viewFor(?int $seat): array
    {
        $viewer = $seat === null ? null : ($this->detectives[$seat] ?? null);
        $knownCards = [];
        $visibleLog = [];
        foreach ($this->log as $entry) {
            $visible = $entry;
            if (($entry['type'] ?? null) === 'show') {
                $maySee = $seat !== null
                    && ($seat === (int) $entry['seat'] || $seat === (int) $entry['to_seat']);
                if (!$maySee) {
                    $visible['card'] = null;
                }
                if ($seat !== null && $seat === (int) $entry['to_seat'] && is_string($entry['card'] ?? null)) {
                    $knownCards[] = ['card' => $entry['card'], 'from_seat' => (int) $entry['seat']];
                }
            }
            $visibleLog[] = $visible;
        }

        $detectives = [];
        foreach ($this->turnOrder as $detectiveSeat) {
            $detective = $this->detectives[$detectiveSeat];
            $detectives[] = [
                'seat' => $detective->seat,
                'suspect' => $detective->suspect->value,
                'status' => $detective->status(),
                'card_count' => count($detective->hand()),
            ];
        }

        return [
            'phase' => $this->isFinished() ? 'finished' : $this->phase,
            'turn_seat' => $this->turnSeat,
            'turn_number' => $this->turnNumber,
            'turn_order' => $this->turnOrder,
            'dice' => $this->dice,
            'detectives' => $detectives,
            'tokens' => $this->orderedTokens(),
            'weapons' => $this->orderedWeapons(),
            'winner_seat' => $this->winnerSeat,
            'termination' => $this->termination,
            'pending' => $this->pendingView(),
            'solution' => $this->isFinished() ? $this->caseFile->toState() : null,
            'hand' => $viewer?->cardIds() ?? [],
            'known_cards' => $knownCards,
            'options' => $this->optionsFor($viewer),
            'log' => $visibleLog,
        ];
    }

    private function assertNotFinished(): void
    {
        if ($this->isFinished()) {
            throw new ClueRuleException('game_finished', 'The game is already finished.');
        }
    }

    private function assertTurn(int $seat): Detective
    {
        $this->assertNotFinished();
        $detective = $this->detectives[$seat] ?? null;
        if ($this->turnSeat !== $seat || $detective === null || !$detective->isActive()) {
            throw new ClueRuleException('not_your_turn', 'It is not this detective\'s turn.');
        }

        return $detective;
    }

    private function assertPhase(string $phase): void
    {
        if ($this->phase !== $phase) {
            throw new ClueRuleException('wrong_phase', 'That action is not available in this phase.');
        }
    }

    /** @return list<string> */
    private function destinationsFor(Detective $detective): array
    {
        if ($this->dice === null) {
            return [];
        }

        return Mansion::destinations(
            $this->tokens[$detective->suspect->value],
            array_sum($this->dice),
            $this->blockedSquaresFor($detective->suspect),
        );
    }

    /** @return list<string> */
    private function blockedSquaresFor(Suspect $movingSuspect): array
    {
        $blocked = [];
        foreach ($this->tokens as $suspectId => $location) {
            if ($suspectId !== $movingSuspect->value && Room::tryFrom($location) === null) {
                $blocked[] = $location;
            }
        }

        return $blocked;
    }

    private function beginDisproof(int $suggesterSeat, Suspect $suspect, Weapon $weapon, Room $room): void
    {
        $startIndex = array_search($suggesterSeat, $this->turnOrder, true);
        if ($startIndex === false) {
            throw new \LogicException('The suggester is not in turn order.');
        }

        $seatCount = count($this->turnOrder);
        for ($offset = 1; $offset < $seatCount; $offset++) {
            $responderSeat = $this->turnOrder[($startIndex + $offset) % $seatCount];
            $responder = $this->detectives[$responderSeat];
            $matches = $responder->matchingCards($suspect, $weapon, $room);
            if ($matches === []) {
                $this->addLog('pass', $responderSeat);
                continue;
            }

            $this->pending = [
                'suggester_seat' => $suggesterSeat,
                'responder_seat' => $responderSeat,
                'suspect' => $suspect->value,
                'weapon' => $weapon->value,
                'room' => $room->value,
            ];
            if ($responder->isPresent()) {
                $this->phase = 'disprove';
                return;
            }

            $shuffled = array_values($this->randomizer->shuffle($matches));
            $this->addLog('show', $responderSeat, [
                'to_seat' => $suggesterSeat,
                'card' => $shuffled[0],
            ]);
            $this->pending = null;
            $this->phase = 'end';
            return;
        }

        $this->pending = null;
        $this->phase = 'end';
        $this->addLog('no_disproof', $suggesterSeat);
    }

    /** @return list<string> */
    private function pendingMatches(Detective $detective): array
    {
        if ($this->pending === null) {
            return [];
        }

        return $detective->matchingCards(
            Suspect::from((string) $this->pending['suspect']),
            Weapon::from((string) $this->pending['weapon']),
            Room::from((string) $this->pending['room']),
        );
    }

    private function advanceTurn(): void
    {
        if ($this->isFinished() || $this->turnSeat === null) {
            return;
        }

        $endingSeat = $this->turnSeat;
        if (isset($this->detectives[$endingSeat])) {
            $this->detectives[$endingSeat]->clearSummoned();
        }
        $startIndex = array_search($endingSeat, $this->turnOrder, true);
        if ($startIndex === false) {
            throw new \LogicException('The current seat is not in turn order.');
        }

        $seatCount = count($this->turnOrder);
        for ($offset = 1; $offset <= $seatCount; $offset++) {
            $candidate = $this->turnOrder[($startIndex + $offset) % $seatCount];
            if ($this->detectives[$candidate]->isActive()) {
                $this->turnSeat = $candidate;
                $this->turnNumber++;
                $this->phase = 'start';
                $this->dice = null;
                $this->pending = null;
                return;
            }
        }

        throw new \LogicException('A Clue game must have an active detective while it is unfinished.');
    }

    private function moveInactiveTokenFromDoor(Detective $detective): void
    {
        $location = $this->tokens[$detective->suspect->value] ?? '';
        $room = Mansion::doorRoom($location);
        if ($room !== null) {
            $this->tokens[$detective->suspect->value] = $room->value;
        }
    }

    private function finishForLastDetective(): bool
    {
        $activeSeats = [];
        foreach ($this->turnOrder as $seat) {
            if ($this->detectives[$seat]->isActive()) {
                $activeSeats[] = $seat;
            }
        }
        if (count($activeSeats) !== 1) {
            return false;
        }

        $this->finish($activeSeats[0], 'last_detective');
        return true;
    }

    private function finish(int $winnerSeat, string $termination): void
    {
        $this->winnerSeat = $winnerSeat;
        $this->termination = $termination;
        $this->phase = 'finished';
        $this->turnSeat = null;
        $this->dice = null;
        $this->pending = null;
        $this->addLog('win', $winnerSeat, ['termination' => $termination]);
    }

    /** @param array<string, mixed> $extra */
    private function addLog(string $type, int $seat, array $extra = []): void
    {
        $this->log[] = array_merge(
            ['n' => count($this->log) + 1, 'type' => $type, 'seat' => $seat],
            $extra,
        );
    }

    /** @return array<string, string> */
    private function orderedTokens(): array
    {
        $tokens = [];
        foreach (Suspect::cases() as $suspect) {
            $tokens[$suspect->value] = $this->tokens[$suspect->value];
        }
        return $tokens;
    }

    /** @return array<string, string> */
    private function orderedWeapons(): array
    {
        $weapons = [];
        foreach (Weapon::cases() as $weapon) {
            $weapons[$weapon->value] = $this->weapons[$weapon->value];
        }
        return $weapons;
    }

    /** @return array{suggester_seat: int, responder_seat: int, suspect: string, weapon: string, room: string}|null */
    private function pendingView(): ?array
    {
        if ($this->pending === null) {
            return null;
        }

        return [
            'suggester_seat' => (int) $this->pending['suggester_seat'],
            'responder_seat' => (int) $this->pending['responder_seat'],
            'suspect' => (string) $this->pending['suspect'],
            'weapon' => (string) $this->pending['weapon'],
            'room' => (string) $this->pending['room'],
        ];
    }

    /** @return array{can_roll: bool, destinations: list<string>, passage: ?string, can_suggest: bool, can_accuse: bool, can_end_turn: bool, show_cards: list<string>} */
    private function optionsFor(?Detective $viewer): array
    {
        $options = [
            'can_roll' => false,
            'destinations' => [],
            'passage' => null,
            'can_suggest' => false,
            'can_accuse' => false,
            'can_end_turn' => false,
            'show_cards' => [],
        ];
        if ($viewer === null || $this->isFinished()) {
            return $options;
        }

        $isOwnTurn = $this->turnSeat === $viewer->seat && $viewer->isActive();
        if ($isOwnTurn) {
            $location = $this->tokens[$viewer->suspect->value] ?? '';
            $room = Room::tryFrom($location);
            $options['can_roll'] = $this->phase === 'start';
            $options['destinations'] = $this->phase === 'move' ? $this->destinationsFor($viewer) : [];
            $options['passage'] = $this->phase === 'start' ? $room?->secretPassage()?->value : null;
            $options['can_suggest'] = $room !== null && (
                $this->phase === 'suggest'
                || ($this->phase === 'start' && $viewer->isSummoned())
            );
            $options['can_accuse'] = $this->phase !== 'disprove';
            $options['can_end_turn'] = in_array($this->phase, ['move', 'suggest', 'end'], true);
        }
        if ($this->phase === 'disprove'
            && $this->pending !== null
            && (int) $this->pending['responder_seat'] === $viewer->seat
            && $viewer->isPresent()
        ) {
            $options['show_cards'] = $this->pendingMatches($viewer);
        }

        return $options;
    }
}
