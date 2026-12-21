<?php

declare(strict_types=1);

namespace Wowie\Api\GuessWho;

final class GuessWhoGame
{
    /** @param list<Turn> $turns */
    private function __construct(
        private readonly CharacterRoster $roster,
        private readonly QuestionCatalogue $catalogue,
        private readonly Character $redSecret,
        private readonly Character $blueSecret,
        private SeatColor $sideToMove,
        private int $ply,
        private array $turns,
        private ?SeatColor $winner,
        private ?string $termination,
    ) {
        if ($redSecret->id === $blueSecret->id) {
            throw new \InvalidArgumentException('The two secret characters must differ.');
        }
    }

    public static function deal(): self
    {
        $characters = CharacterRoster::standard()->all();
        $redIndex = random_int(0, count($characters) - 1);
        do {
            $blueIndex = random_int(0, count($characters) - 1);
        } while ($blueIndex === $redIndex);

        return self::start($characters[$redIndex]->id, $characters[$blueIndex]->id);
    }

    public static function start(string $redSecretId, string $blueSecretId): self
    {
        $roster = CharacterRoster::standard();

        return new self(
            $roster,
            QuestionCatalogue::standard(),
            $roster->get($redSecretId),
            $roster->get($blueSecretId),
            SeatColor::Red,
            0,
            [],
            null,
            null,
        );
    }

    /** @param array<string, mixed> $state */
    public static function fromState(array $state): self
    {
        $roster = CharacterRoster::standard();
        $turns = [];
        foreach (is_array($state['turns'] ?? null) ? array_values($state['turns']) : [] as $turn) {
            if (is_array($turn)) {
                $turns[] = Turn::fromArray($turn);
            }
        }

        return new self(
            $roster,
            QuestionCatalogue::standard(),
            $roster->get((string) ($state['red_secret_id'] ?? '')),
            $roster->get((string) ($state['blue_secret_id'] ?? '')),
            SeatColor::from((string) ($state['side_to_move'] ?? '')),
            (int) ($state['ply'] ?? 0),
            $turns,
            ($state['winner'] ?? null) === null ? null : SeatColor::from((string) $state['winner']),
            ($state['termination'] ?? null) === null ? null : (string) $state['termination'],
        );
    }

    /** @return array{red_secret_id: string, blue_secret_id: string, side_to_move: string, ply: int, turns: list<array>, winner: ?string, termination: ?string} */
    public function toState(): array
    {
        return [
            'red_secret_id' => $this->redSecret->id,
            'blue_secret_id' => $this->blueSecret->id,
            'side_to_move' => $this->sideToMove->value,
            'ply' => $this->ply,
            'turns' => array_map(static fn (Turn $turn): array => $turn->toArray(), $this->turns),
            'winner' => $this->winner?->value,
            'termination' => $this->termination,
        ];
    }

    public function ask(SeatColor $seat, string $questionId): Turn
    {
        $this->assertCanAct($seat);
        try {
            $question = $this->catalogue->get($questionId);
        } catch (\InvalidArgumentException) {
            throw new GuessWhoRuleException('unknown_question', 'The requested question is not in the catalogue.');
        }
        foreach ($this->turns as $turn) {
            if ($turn->color === $seat && $turn->type === 'question' && $turn->questionId === $questionId) {
                throw new GuessWhoRuleException('question_already_asked', 'This player has already asked that question.');
            }
        }

        $answer = $question->matches($this->secretFor($seat->opponent()));
        $turn = Turn::question($this->ply + 1, $seat, $questionId, $answer);
        $this->commit($turn);

        return $turn;
    }

    public function guess(SeatColor $seat, string $characterId): Turn
    {
        $this->assertCanAct($seat);
        try {
            $character = $this->roster->get($characterId);
        } catch (\InvalidArgumentException) {
            throw new GuessWhoRuleException('unknown_character', 'The requested character is not in the roster.');
        }
        if (!in_array($character->id, $this->remainingFor($seat), true)) {
            throw new GuessWhoRuleException('character_eliminated', 'That character has already been eliminated.');
        }

        $correct = $character->id === $this->secretFor($seat->opponent())->id;
        $turn = Turn::guess($this->ply + 1, $seat, $character->id, $correct);
        $this->commit($turn);
        $this->winner = $correct ? $seat : $seat->opponent();
        $this->termination = $correct ? 'correct_guess' : 'wrong_guess';

        return $turn;
    }

    public function resign(SeatColor $seat): void
    {
        if ($this->isFinished()) {
            throw new GuessWhoRuleException('game_finished', 'The game is already finished.');
        }
        $this->winner = $seat->opponent();
        $this->termination = 'resignation';
    }

    public function sideToMove(): SeatColor
    {
        return $this->sideToMove;
    }

    public function ply(): int
    {
        return $this->ply;
    }

    /** @return list<Turn> */
    public function turns(): array
    {
        return $this->turns;
    }

    public function secretFor(SeatColor $seat): Character
    {
        return $seat === SeatColor::Red ? $this->redSecret : $this->blueSecret;
    }

    /** @return list<string> */
    public function remainingFor(SeatColor $seat): array
    {
        $remaining = $this->roster->all();
        foreach ($this->turns as $turn) {
            if ($turn->color !== $seat || $turn->type !== 'question' || $turn->questionId === null) {
                continue;
            }
            $question = $this->catalogue->get($turn->questionId);
            $remaining = array_values(array_filter(
                $remaining,
                static fn (Character $character): bool => $question->matches($character) === $turn->answer,
            ));
        }

        return array_map(static fn (Character $character): string => $character->id, $remaining);
    }

    public function isFinished(): bool
    {
        return $this->termination !== null;
    }

    public function winner(): ?SeatColor
    {
        return $this->winner;
    }

    public function termination(): ?string
    {
        return $this->termination;
    }

    private function assertCanAct(SeatColor $seat): void
    {
        if ($this->isFinished()) {
            throw new GuessWhoRuleException('game_finished', 'The game is already finished.');
        }
        if ($seat !== $this->sideToMove) {
            throw new GuessWhoRuleException('not_your_turn', 'It is not this player\'s turn.');
        }
    }

    private function commit(Turn $turn): void
    {
        $this->turns[] = $turn;
        $this->ply = $turn->ply;
        $this->sideToMove = $this->sideToMove->opponent();
    }
}
