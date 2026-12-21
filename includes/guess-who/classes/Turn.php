<?php

declare(strict_types=1);

namespace Wowie\Api\GuessWho;

final class Turn
{
    private function __construct(
        public readonly int $ply,
        public readonly SeatColor $color,
        public readonly string $type,
        public readonly ?string $questionId,
        public readonly ?string $characterId,
        public readonly bool $answer,
    ) {
        if ($ply < 1) {
            throw new \InvalidArgumentException('Turn ply must be positive.');
        }
        if ($type === 'question' && ($questionId === null || $characterId !== null)) {
            throw new \InvalidArgumentException('Question turns require only a question id.');
        }
        if ($type === 'guess' && ($characterId === null || $questionId !== null)) {
            throw new \InvalidArgumentException('Guess turns require only a character id.');
        }
        if ($type !== 'question' && $type !== 'guess') {
            throw new \InvalidArgumentException('Unknown turn type.');
        }
    }

    public static function question(int $ply, SeatColor $color, string $questionId, bool $answer): self
    {
        return new self($ply, $color, 'question', $questionId, null, $answer);
    }

    public static function guess(int $ply, SeatColor $color, string $characterId, bool $answer): self
    {
        return new self($ply, $color, 'guess', null, $characterId, $answer);
    }

    /** @return array{ply: int, color: string, type: string, question_id: ?string, character_id: ?string, answer: bool} */
    public function toArray(): array
    {
        return [
            'ply' => $this->ply,
            'color' => $this->color->value,
            'type' => $this->type,
            'question_id' => $this->questionId,
            'character_id' => $this->characterId,
            'answer' => $this->answer,
        ];
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        return new self(
            (int) ($data['ply'] ?? 0),
            SeatColor::from((string) ($data['color'] ?? '')),
            (string) ($data['type'] ?? ''),
            ($data['question_id'] ?? null) === null ? null : (string) $data['question_id'],
            ($data['character_id'] ?? null) === null ? null : (string) $data['character_id'],
            (bool) ($data['answer'] ?? false),
        );
    }
}
