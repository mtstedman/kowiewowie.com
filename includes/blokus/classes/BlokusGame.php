<?php

declare(strict_types=1);

namespace Wowie\Api\Blokus;

final class BlokusGame
{
    /**
     * @param array<string, list<string>> $remaining
     * @param list<Color> $blocked
     * @param array<string, ?string> $lastPiece
     * @param array<string, int> $scores
     * @param list<Color> $winners
     */
    private function __construct(
        private Board $board,
        private array $remaining,
        private ?Color $currentColor,
        private int $turn,
        private array $blocked,
        private array $lastPiece,
        private array $scores,
        private array $winners,
        private ?string $termination,
    ) {
    }

    public static function start(): self
    {
        $pieceIds = array_column(Piece::catalog(), 'id');
        $remaining = [];
        $lastPiece = [];
        $scores = [];
        foreach (Color::cases() as $color) {
            $remaining[$color->value] = $pieceIds;
            $lastPiece[$color->value] = null;
            $scores[$color->value] = -89;
        }

        return new self(Board::empty(), $remaining, Color::Blue, 0, [], $lastPiece, $scores, [], null);
    }

    /** @param array<string, mixed> $state */
    public static function fromState(array $state): self
    {
        $board = Board::fromArray(is_array($state['board'] ?? null) ? $state['board'] : []);
        $remainingState = is_array($state['remaining'] ?? null) ? $state['remaining'] : [];
        $lastPieceState = is_array($state['last_piece'] ?? null) ? $state['last_piece'] : [];
        $catalogIds = array_column(Piece::catalog(), 'id');
        $remaining = [];
        $lastPiece = [];

        foreach (Color::cases() as $color) {
            $items = $remainingState[$color->value] ?? null;
            if (!is_array($items) || !array_is_list($items)) {
                throw new BlokusRuleException('invalid_state', 'Every color must have an ordered remaining-piece list.');
            }
            $seen = [];
            foreach ($items as $pieceId) {
                if (!is_string($pieceId) || !in_array($pieceId, $catalogIds, true) || isset($seen[$pieceId])) {
                    throw new BlokusRuleException('invalid_state', 'Remaining pieces must be unique catalog identifiers.');
                }
                $seen[$pieceId] = true;
            }
            $remaining[$color->value] = array_values($items);

            $last = $lastPieceState[$color->value] ?? null;
            if ($last !== null && (!is_string($last) || !in_array($last, $catalogIds, true))) {
                throw new BlokusRuleException('invalid_state', 'Last pieces must be null or catalog identifiers.');
            }
            $lastPiece[$color->value] = $last;
        }

        $currentValue = $state['current_color'] ?? null;
        try {
            $currentColor = $currentValue === null ? null : Color::from((string) $currentValue);
        } catch (\ValueError) {
            throw new BlokusRuleException('invalid_state', 'The current Blokus color is invalid.');
        }

        $blockedState = $state['blocked'] ?? [];
        if (!is_array($blockedState) || !array_is_list($blockedState)) {
            throw new BlokusRuleException('invalid_state', 'Blocked colors must be an ordered list.');
        }
        $blocked = [];
        foreach ($blockedState as $value) {
            try {
                $color = Color::from((string) $value);
            } catch (\ValueError) {
                throw new BlokusRuleException('invalid_state', 'The blocked-color list contains an unknown color.');
            }
            if (!in_array($color, $blocked, true)) {
                $blocked[] = $color;
            }
        }

        $turn = (int) ($state['turn'] ?? 0);
        if ($turn < 0) {
            throw new BlokusRuleException('invalid_state', 'The Blokus turn number cannot be negative.');
        }
        $termination = $state['termination'] ?? null;
        if ($termination !== null && $termination !== 'no_legal_moves') {
            throw new BlokusRuleException('invalid_state', 'The Blokus termination value is invalid.');
        }
        if ($termination === null && $currentColor === null) {
            throw new BlokusRuleException('invalid_state', 'An active Blokus game must have a current color.');
        }

        $scores = array_fill_keys(array_map(static fn (Color $color): string => $color->value, Color::cases()), 0);
        $game = new self(
            $board,
            $remaining,
            $termination === null ? $currentColor : null,
            $turn,
            $blocked,
            $lastPiece,
            $scores,
            [],
            $termination,
        );
        if ($game->termination === null) {
            $game->settleFrom($game->currentColor);
        }
        $game->refreshResults();

        return $game;
    }

    /**
     * @return array{
     *   board: list<list<?string>>,
     *   remaining: array<string, list<string>>,
     *   current_color: ?string,
     *   turn: int,
     *   blocked: list<string>,
     *   last_piece: array<string, ?string>,
     *   scores: array<string, int>,
     *   winners: list<string>,
     *   termination: ?string
     * }
     */
    public function toState(): array
    {
        return [
            'board' => $this->board->toArray(),
            'remaining' => $this->remaining,
            'current_color' => $this->currentColor?->value,
            'turn' => $this->turn,
            'blocked' => array_map(static fn (Color $color): string => $color->value, $this->blocked),
            'last_piece' => $this->lastPiece,
            'scores' => $this->scores,
            'winners' => array_map(static fn (Color $color): string => $color->value, $this->winners),
            'termination' => $this->termination,
        ];
    }

    public function place(Color $color, Placement $placement): void
    {
        if ($this->termination !== null) {
            throw new BlokusRuleException('game_finished', 'The Blokus game is already finished.');
        }
        if ($color !== $this->currentColor) {
            throw new BlokusRuleException('not_your_turn', 'It is not this color\'s turn.');
        }

        $piece = Piece::fromId($placement->pieceId);
        if (!in_array($piece->id, $this->remaining[$color->value], true)) {
            throw new BlokusRuleException('piece_already_used', 'That Blokus piece is no longer available.');
        }

        $nextBoard = $this->board->withPlacement($color, $piece, $placement);
        $remaining = array_values(array_filter(
            $this->remaining[$color->value],
            static fn (string $pieceId): bool => $pieceId !== $piece->id,
        ));

        $this->board = $nextBoard;
        $this->remaining[$color->value] = $remaining;
        $this->lastPiece[$color->value] = $piece->id;
        $this->blocked = array_values(array_filter(
            $this->blocked,
            static fn (Color $blocked): bool => $blocked !== $color,
        ));
        $this->turn++;
        $this->refreshResults();
        $this->settleFrom($color->next());
        $this->refreshResults();
    }

    public function board(): Board
    {
        return $this->board;
    }

    public function currentColor(): ?Color
    {
        return $this->currentColor;
    }

    public function turn(): int
    {
        return $this->turn;
    }

    public function isFinished(): bool
    {
        return $this->termination !== null;
    }

    /** @return array<string, int> */
    public function scores(): array
    {
        return $this->scores;
    }

    /** @return list<Color> */
    public function winners(): array
    {
        return $this->winners;
    }

    public function termination(): ?string
    {
        return $this->termination;
    }

    private function settleFrom(?Color $candidate): void
    {
        if ($candidate === null || $this->termination !== null) {
            return;
        }

        $color = $candidate;
        for ($checked = 0; $checked < count(Color::cases()); $checked++) {
            if (!in_array($color, $this->blocked, true)) {
                if ($this->hasLegalPlacement($color)) {
                    $this->currentColor = $color;
                    return;
                }
                $this->blocked[] = $color;
            }
            $color = $color->next();
        }

        $this->currentColor = null;
        $this->termination = 'no_legal_moves';
    }

    private function hasLegalPlacement(Color $color): bool
    {
        $anchors = $this->board->anchors($color);
        if ($anchors === [] || $this->remaining[$color->value] === []) {
            return false;
        }

        foreach ($this->remaining[$color->value] as $pieceId) {
            $piece = Piece::fromId($pieceId);
            foreach (self::orientations($piece) as $orientation) {
                $origins = [];
                foreach ($anchors as [$anchorX, $anchorY]) {
                    foreach ($orientation['cells'] as [$cellX, $cellY]) {
                        $x = $anchorX - $cellX;
                        $y = $anchorY - $cellY;
                        $originKey = $x . ':' . $y;
                        if (isset($origins[$originKey])) {
                            continue;
                        }
                        $origins[$originKey] = true;
                        $placement = new Placement($pieceId, $orientation['rotation'], $orientation['reflected'], $x, $y);
                        if ($this->board->canPlace($color, $piece, $placement)) {
                            return true;
                        }
                    }
                }
            }
        }

        return false;
    }

    /** @return list<array{rotation: int, reflected: bool, cells: list<array{int, int}>}> */
    private static function orientations(Piece $piece): array
    {
        static $cache = [];
        if (isset($cache[$piece->id])) {
            return $cache[$piece->id];
        }

        $orientations = [];
        $seen = [];
        foreach ([false, true] as $reflected) {
            for ($rotation = 0; $rotation < 4; $rotation++) {
                $placement = new Placement($piece->id, $rotation, $reflected, 0, 0);
                $cells = $placement->cells($piece);
                $signature = implode(';', array_map(
                    static fn (array $cell): string => $cell[0] . ':' . $cell[1],
                    $cells,
                ));
                if (isset($seen[$signature])) {
                    continue;
                }
                $seen[$signature] = true;
                $orientations[] = ['rotation' => $rotation, 'reflected' => $reflected, 'cells' => $cells];
            }
        }
        $cache[$piece->id] = $orientations;

        return $orientations;
    }

    private function refreshResults(): void
    {
        foreach (Color::cases() as $color) {
            $remainingSquares = 0;
            foreach ($this->remaining[$color->value] as $pieceId) {
                $remainingSquares += Piece::fromId($pieceId)->size();
            }
            if ($remainingSquares === 0) {
                $this->scores[$color->value] = 15 + ($this->lastPiece[$color->value] === 'I1' ? 5 : 0);
            } else {
                $this->scores[$color->value] = -$remainingSquares;
            }
        }

        $this->winners = [];
        if ($this->termination === null) {
            return;
        }
        $winningScore = max($this->scores);
        foreach (Color::cases() as $color) {
            if ($this->scores[$color->value] === $winningScore) {
                $this->winners[] = $color;
            }
        }
    }
}
