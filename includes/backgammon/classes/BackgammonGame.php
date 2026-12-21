<?php

declare(strict_types=1);

namespace Wowie\Api\Backgammon;

final class BackgammonGame
{
    /**
     * @param array{white: int, black: int} $openingRoll
     * @param null|array{dice: array{0: int, 1: int}, remaining: list<int>, steps: list<Step>} $turn
     * @param null|array{number: int, color: string, dice: array{0: int, 1: int}, steps: list<array{from: int|string, to: int|string, die: int, hit: bool}>, passed: bool} $lastTurn
     */
    private function __construct(
        private Board $board,
        private Color $sideToMove,
        private string $phase,
        private array $openingRoll,
        private ?array $turn,
        private int $turnNumber,
        private ?array $lastTurn,
        private ?Color $winner,
        private ?string $termination,
        private ?string $winType,
        private readonly MoveGenerator $moveGenerator = new MoveGenerator(),
    ) {
    }

    public static function start(DiceRoller $roller): self
    {
        do {
            $white = $roller->rollDie();
            $black = $roller->rollDie();
            self::assertDie($white);
            self::assertDie($black);
        } while ($white === $black);

        $dice = new Dice($white, $black);
        return new self(
            Board::initial(),
            $white > $black ? Color::White : Color::Black,
            'move',
            ['white' => $white, 'black' => $black],
            ['dice' => $dice->values(), 'remaining' => $dice->uses(), 'steps' => []],
            0,
            null,
            null,
            null,
            null,
        );
    }

    /** @param array<string, mixed> $state */
    public static function fromState(array $state): self
    {
        $opening = $state['opening_roll'] ?? null;
        if (!is_array($opening)) {
            throw new \InvalidArgumentException('The opening roll is required.');
        }
        $white = $opening['white'] ?? null;
        $black = $opening['black'] ?? null;
        if (!is_int($white) || !is_int($black)) {
            throw new \InvalidArgumentException('The opening roll must contain integer dice.');
        }
        self::assertDie($white);
        self::assertDie($black);

        $turn = null;
        if (($state['turn'] ?? null) !== null) {
            $turnData = $state['turn'];
            if (!is_array($turnData) || !is_array($turnData['dice'] ?? null)
                || !is_array($turnData['remaining'] ?? null) || !is_array($turnData['steps'] ?? null)) {
                throw new \InvalidArgumentException('Invalid turn state.');
            }
            $dice = array_values($turnData['dice']);
            if (count($dice) !== 2 || !is_int($dice[0]) || !is_int($dice[1])) {
                throw new \InvalidArgumentException('A turn must contain two dice.');
            }
            $rolled = new Dice($dice[0], $dice[1]);
            $remaining = [];
            foreach (array_values($turnData['remaining']) as $die) {
                if (!is_int($die)) {
                    throw new \InvalidArgumentException('Remaining dice must be integers.');
                }
                self::assertDie($die);
                $remaining[] = $die;
            }
            $steps = [];
            foreach (array_values($turnData['steps']) as $step) {
                if (!is_array($step)) {
                    throw new \InvalidArgumentException('Turn steps must be objects.');
                }
                $steps[] = Step::fromArray($step);
            }
            if (count($remaining) + count($steps) !== count($rolled->uses())) {
                throw new \InvalidArgumentException('Turn dice usage is inconsistent.');
            }
            $turn = ['dice' => $rolled->values(), 'remaining' => $remaining, 'steps' => $steps];
        }

        $phase = (string) ($state['phase'] ?? '');
        if (!in_array($phase, ['roll', 'move', 'finished'], true)) {
            throw new \InvalidArgumentException('Unknown backgammon phase.');
        }
        if (($phase === 'move') !== ($turn !== null)) {
            throw new \InvalidArgumentException('Only the move phase may contain a turn.');
        }

        $lastTurn = $state['last_turn'] ?? null;
        if ($lastTurn !== null && !is_array($lastTurn)) {
            throw new \InvalidArgumentException('Invalid last turn state.');
        }
        if (is_array($lastTurn)) {
            $lastTurn = self::normalizeLastTurn($lastTurn);
        }

        $winner = ($state['winner'] ?? null) === null ? null : Color::from((string) $state['winner']);
        $termination = ($state['termination'] ?? null) === null ? null : (string) $state['termination'];
        $winType = ($state['win_type'] ?? null) === null ? null : (string) $state['win_type'];
        if (($phase === 'finished') !== ($winner !== null && $termination !== null && $winType !== null)) {
            throw new \InvalidArgumentException('Finished state fields are inconsistent.');
        }

        return new self(
            Board::fromArray(is_array($state['board'] ?? null) ? $state['board'] : []),
            Color::from((string) ($state['side_to_move'] ?? '')),
            $phase,
            ['white' => $white, 'black' => $black],
            $turn,
            (int) ($state['turn_number'] ?? 0),
            $lastTurn,
            $winner,
            $termination,
            $winType,
        );
    }

    /** @return array<string, mixed> */
    public function toState(): array
    {
        $turn = null;
        if ($this->turn !== null) {
            $turn = [
                'dice' => $this->turn['dice'],
                'remaining' => array_values($this->turn['remaining']),
                'steps' => array_map(static fn (Step $step): array => $step->toArray(), $this->turn['steps']),
            ];
        }
        return [
            'board' => $this->board->toArray(),
            'side_to_move' => $this->sideToMove->value,
            'phase' => $this->phase,
            'opening_roll' => $this->openingRoll,
            'turn' => $turn,
            'turn_number' => $this->turnNumber,
            'last_turn' => $this->lastTurn,
            'winner' => $this->winner?->value,
            'termination' => $this->termination,
            'win_type' => $this->winType,
        ];
    }

    public function board(): Board
    {
        return $this->board;
    }

    public function sideToMove(): Color
    {
        return $this->sideToMove;
    }

    public function phase(): string
    {
        return $this->phase;
    }

    /** @return list<Step> */
    public function legalSteps(): array
    {
        if ($this->phase !== 'move' || $this->turn === null || $this->isFinished()) {
            return [];
        }
        return $this->moveGenerator->legalSteps($this->board, $this->sideToMove, $this->turn['remaining']);
    }

    public function canUndo(): bool
    {
        return $this->phase === 'move' && $this->turn !== null && $this->turn['steps'] !== [] && !$this->isFinished();
    }

    public function canEndTurn(): bool
    {
        return $this->phase === 'move' && $this->turn !== null && $this->legalSteps() === [] && !$this->isFinished();
    }

    public function turnNumber(): int
    {
        return $this->turnNumber;
    }

    public function lastTurn(): ?array
    {
        return $this->lastTurn;
    }

    public function isFinished(): bool
    {
        return $this->phase === 'finished';
    }

    public function winner(): ?Color
    {
        return $this->winner;
    }

    public function termination(): ?string
    {
        return $this->termination;
    }

    public function winType(): ?string
    {
        return $this->winType;
    }

    public function roll(Color $seat, DiceRoller $roller): void
    {
        $this->assertPlayableBy($seat, 'roll');
        $dice = Dice::roll($roller);
        $this->turn = ['dice' => $dice->values(), 'remaining' => $dice->uses(), 'steps' => []];
        $this->phase = 'move';
        if ($this->legalSteps() === []) {
            $this->completeTurn(true);
        }
    }

    public function move(Color $seat, int|string $from, int|string $to, int $die): Step
    {
        $this->assertPlayableBy($seat, 'move');
        $selected = null;
        foreach ($this->legalSteps() as $step) {
            if ($step->from === $from && $step->to === $to && $step->die === $die) {
                $selected = $step;
                break;
            }
        }
        if ($selected === null || $this->turn === null) {
            throw new BackgammonRuleException('illegal_step', 'The requested step is not legal.');
        }

        $this->board = $this->board->apply($this->sideToMove, $selected);
        $this->turn['steps'][] = $selected;
        $this->turn['remaining'] = self::removeDie($this->turn['remaining'], $selected->die);

        if ($this->board->offCount($this->sideToMove) === 15) {
            $winner = $this->sideToMove;
            $this->recordCurrentTurn(false);
            $this->winner = $winner;
            $this->termination = 'borne_off';
            $this->winType = $this->borneOffWinType($winner);
            $this->phase = 'finished';
        }
        return $selected;
    }

    public function undo(Color $seat): void
    {
        $this->assertPlayableBy($seat, 'move');
        if ($this->turn === null || $this->turn['steps'] === []) {
            throw new BackgammonRuleException('nothing_to_undo', 'There is no step to undo.');
        }
        $step = array_pop($this->turn['steps']);
        $this->board = $this->board->undo($this->sideToMove, $step);
        $this->turn['remaining'] = $this->remainingAfter($this->turn['dice'], $this->turn['steps']);
    }

    public function endTurn(Color $seat): void
    {
        $this->assertPlayableBy($seat, 'move');
        if ($this->legalSteps() !== []) {
            throw new BackgammonRuleException('turn_not_complete', 'Every playable die must be used before ending the turn.');
        }
        $this->completeTurn(false);
    }

    public function resign(Color $seat): void
    {
        if ($this->isFinished()) {
            throw new BackgammonRuleException('game_finished', 'The game is already finished.');
        }
        $this->winner = $seat->opponent();
        $this->termination = 'resignation';
        $this->winType = 'single';
        $this->phase = 'finished';
        $this->turn = null;
    }

    private function assertPlayableBy(Color $seat, string $phase): void
    {
        if ($this->isFinished()) {
            throw new BackgammonRuleException('game_finished', 'The game is already finished.');
        }
        if ($seat !== $this->sideToMove) {
            throw new BackgammonRuleException('not_your_turn', 'It is not this player\'s turn.');
        }
        if ($this->phase !== $phase) {
            throw new BackgammonRuleException('wrong_phase', 'That action is not available in the current phase.');
        }
    }

    private function completeTurn(bool $passed): void
    {
        $this->recordCurrentTurn($passed);
        $this->sideToMove = $this->sideToMove->opponent();
        $this->phase = 'roll';
    }

    private function recordCurrentTurn(bool $passed): void
    {
        if ($this->turn === null) {
            throw new \LogicException('There is no turn to record.');
        }
        $this->turnNumber++;
        $this->lastTurn = [
            'number' => $this->turnNumber,
            'color' => $this->sideToMove->value,
            'dice' => $this->turn['dice'],
            'steps' => array_map(static fn (Step $step): array => $step->toArray(), $this->turn['steps']),
            'passed' => $passed,
        ];
        $this->turn = null;
    }

    private function borneOffWinType(Color $winner): string
    {
        $loser = $winner->opponent();
        if ($this->board->offCount($loser) > 0) {
            return 'single';
        }
        if ($this->board->barCount($loser) > 0) {
            return 'backgammon';
        }
        foreach ($winner->home() as $point) {
            if ($this->board->colorAt($point) === $loser) {
                return 'backgammon';
            }
        }
        return 'gammon';
    }

    /** @param array{0: int, 1: int} $dice @param list<Step> $steps @return list<int> */
    private function remainingAfter(array $dice, array $steps): array
    {
        $remaining = (new Dice($dice[0], $dice[1]))->uses();
        foreach ($steps as $step) {
            $remaining = self::removeDie($remaining, $step->die);
        }
        return $remaining;
    }

    /** @param list<int> $remaining @return list<int> */
    private static function removeDie(array $remaining, int $die): array
    {
        $index = array_search($die, $remaining, true);
        if ($index === false) {
            throw new \LogicException('The selected die is not available.');
        }
        unset($remaining[$index]);
        return array_values($remaining);
    }

    private static function assertDie(int $die): void
    {
        if ($die < 1 || $die > 6) {
            throw new \InvalidArgumentException('A die must be between 1 and 6.');
        }
    }

    /** @param array<string, mixed> $turn @return array{number: int, color: string, dice: array{0: int, 1: int}, steps: list<array{from: int|string, to: int|string, die: int, hit: bool}>, passed: bool} */
    private static function normalizeLastTurn(array $turn): array
    {
        $dice = array_values(is_array($turn['dice'] ?? null) ? $turn['dice'] : []);
        if (count($dice) !== 2 || !is_int($dice[0]) || !is_int($dice[1])) {
            throw new \InvalidArgumentException('The last turn must contain two dice.');
        }
        $steps = [];
        foreach (is_array($turn['steps'] ?? null) ? array_values($turn['steps']) : [] as $step) {
            if (!is_array($step)) {
                throw new \InvalidArgumentException('Last turn steps must be objects.');
            }
            $steps[] = Step::fromArray($step)->toArray();
        }
        $color = Color::from((string) ($turn['color'] ?? ''));
        return [
            'number' => (int) ($turn['number'] ?? 0),
            'color' => $color->value,
            'dice' => (new Dice($dice[0], $dice[1]))->values(),
            'steps' => $steps,
            'passed' => (bool) ($turn['passed'] ?? false),
        ];
    }
}
