<?php

declare(strict_types=1);

namespace Wowie\Api\Checkers;

final class CheckersGame
{
    private function __construct(
        private Board $board,
        private Color $sideToMove,
        private int $ply,
        private int $noProgressPlies,
        private ?Color $winner,
        private ?string $termination,
        private ?Move $lastMove,
    ) {
    }

    public static function start(): self
    {
        return new self(Board::initial(), Color::Black, 0, 0, null, null, null);
    }

    /** @param array<string, mixed> $state */
    public static function fromState(array $state): self
    {
        $game = new self(
            Board::fromArray(is_array($state['pieces'] ?? null) ? $state['pieces'] : []),
            Color::from((string) ($state['side_to_move'] ?? '')),
            (int) ($state['ply'] ?? 0),
            (int) ($state['no_progress_plies'] ?? 0),
            ($state['winner'] ?? null) === null ? null : Color::from((string) $state['winner']),
            ($state['termination'] ?? null) === null ? null : (string) $state['termination'],
            is_array($state['last_move'] ?? null) ? Move::fromArray($state['last_move']) : null,
        );
        if ($game->termination === null) {
            $game->settleCurrentTurn();
        }

        return $game;
    }

    /** @return array{pieces: array, side_to_move: string, ply: int, no_progress_plies: int, winner: ?string, termination: ?string, last_move: ?array} */
    public function toState(): array
    {
        return [
            'pieces' => $this->board->toArray(),
            'side_to_move' => $this->sideToMove->value,
            'ply' => $this->ply,
            'no_progress_plies' => $this->noProgressPlies,
            'winner' => $this->winner?->value,
            'termination' => $this->termination,
            'last_move' => $this->lastMove?->toArray(),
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

    public function ply(): int
    {
        return $this->ply;
    }

    public function lastMove(): ?Move
    {
        return $this->lastMove;
    }

    /** @return list<Move> */
    public function legalMoves(): array
    {
        return $this->isFinished() ? [] : $this->board->legalMoves($this->sideToMove);
    }

    /** @param list<string> $path */
    public function play(Color $seat, array $path): Move
    {
        if ($this->isFinished()) {
            throw new CheckersRuleException('game_finished', 'The game is already finished.');
        }
        if ($seat !== $this->sideToMove) {
            throw new CheckersRuleException('not_your_turn', 'It is not this player\'s turn.');
        }

        $legalMoves = $this->board->legalMoves($this->sideToMove);
        $requestedPath = array_is_list($path) ? $path : [];
        foreach ($legalMoves as $move) {
            if ($move->path === $requestedPath) {
                return $this->commit($move);
            }
        }

        foreach ($legalMoves as $move) {
            if ($move->captures !== [] && self::isIncompletePrefix($requestedPath, $move->path)) {
                throw new CheckersRuleException('incomplete_capture', 'The complete capture sequence must be played.');
            }
        }

        if ($legalMoves !== [] && $legalMoves[0]->captures !== [] && $this->isQuietMove($requestedPath)) {
            throw new CheckersRuleException('capture_required', 'A capture is available and must be played.');
        }

        throw new CheckersRuleException('illegal_move', 'The requested move is not legal.');
    }

    public function resign(Color $seat): void
    {
        if ($this->isFinished()) {
            throw new CheckersRuleException('game_finished', 'The game is already finished.');
        }
        $this->winner = $seat->opponent();
        $this->termination = 'resignation';
    }

    public function isFinished(): bool
    {
        return $this->termination !== null;
    }

    public function winner(): ?Color
    {
        return $this->winner;
    }

    public function termination(): ?string
    {
        return $this->termination;
    }

    /** @return array{black: int, red: int} */
    public function capturedCounts(): array
    {
        $remaining = [Color::Black->value => 0, Color::Red->value => 0];
        foreach ($this->board->toArray() as $piece) {
            $remaining[$piece['color']]++;
        }

        return [
            'black' => max(0, 12 - $remaining['black']),
            'red' => max(0, 12 - $remaining['red']),
        ];
    }

    private function commit(Move $move): Move
    {
        $movingPiece = $this->board->pieceAt($move->path[0]);
        $this->board = $this->board->apply($move);
        $this->lastMove = $move;
        $this->ply++;
        $this->noProgressPlies = $move->captures !== [] || ($movingPiece !== null && !$movingPiece->isKing())
            ? 0
            : $this->noProgressPlies + 1;
        $this->sideToMove = $this->sideToMove->opponent();
        $this->settleCurrentTurn();

        return $move;
    }

    private function settleCurrentTurn(): void
    {
        $pieceCount = 0;
        foreach ($this->board->toArray() as $piece) {
            if ($piece['color'] === $this->sideToMove->value) {
                $pieceCount++;
            }
        }
        if ($pieceCount === 0) {
            $this->winner = $this->sideToMove->opponent();
            $this->termination = 'no_pieces';
            return;
        }
        if ($this->board->legalMoves($this->sideToMove) === []) {
            $this->winner = $this->sideToMove->opponent();
            $this->termination = 'no_moves';
            return;
        }
        if ($this->noProgressPlies >= 80) {
            $this->winner = null;
            $this->termination = 'no_progress';
        }
    }

    /** @param list<mixed> $prefix @param list<string> $path */
    private static function isIncompletePrefix(array $prefix, array $path): bool
    {
        if (count($prefix) < 2 || count($prefix) >= count($path)) {
            return false;
        }
        foreach ($prefix as $index => $square) {
            if (!is_string($square) || $square !== $path[$index]) {
                return false;
            }
        }

        return true;
    }

    /** @param list<mixed> $path */
    private function isQuietMove(array $path): bool
    {
        if (count($path) !== 2 || !is_string($path[0]) || !is_string($path[1])) {
            return false;
        }
        if (preg_match('/^[a-h][1-8]$/', $path[0]) !== 1 || preg_match('/^[a-h][1-8]$/', $path[1]) !== 1) {
            return false;
        }
        $piece = $this->board->pieceAt($path[0]);
        if ($piece === null || $piece->color !== $this->sideToMove || $this->board->pieceAt($path[1]) !== null) {
            return false;
        }
        $fileDelta = ord($path[1][0]) - ord($path[0][0]);
        $rankDelta = (int) $path[1][1] - (int) $path[0][1];
        foreach ($piece->directions() as [$allowedFile, $allowedRank]) {
            if ($fileDelta === $allowedFile && $rankDelta === $allowedRank) {
                return true;
            }
        }

        return false;
    }
}
