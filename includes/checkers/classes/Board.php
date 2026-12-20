<?php

declare(strict_types=1);

namespace Wowie\Api\Checkers;

final class Board
{
    /** @param array<string, Piece> $pieces */
    private function __construct(private readonly array $pieces)
    {
    }

    public static function initial(): self
    {
        $pieces = [];
        for ($rank = 1; $rank <= 8; $rank++) {
            if ($rank > 3 && $rank < 6) {
                continue;
            }
            $color = $rank <= 3 ? Color::Black : Color::Red;
            for ($file = 1; $file <= 8; $file++) {
                $square = self::coordsToSquare($file, $rank);
                if (self::isDark($square)) {
                    $pieces[$square] = new Man($color);
                }
            }
        }

        return new self($pieces);
    }

    /** @param list<array{square: string, color: string, king: bool}> $pieces */
    public static function fromArray(array $pieces): self
    {
        $board = [];
        foreach ($pieces as $data) {
            if (!is_array($data)) {
                throw new \InvalidArgumentException('Each board entry must describe a piece.');
            }
            $square = (string) ($data['square'] ?? '');
            self::assertPlayableSquare($square);
            if (isset($board[$square])) {
                throw new \InvalidArgumentException('Only one piece may occupy a square.');
            }
            $color = Color::from((string) ($data['color'] ?? ''));
            $board[$square] = !empty($data['king']) ? new King($color) : new Man($color);
        }

        return new self($board);
    }

    /** @return list<array{square: string, color: string, king: bool}> */
    public function toArray(): array
    {
        $pieces = $this->pieces;
        ksort($pieces, SORT_STRING);
        $result = [];
        foreach ($pieces as $square => $piece) {
            $result[] = [
                'square' => $square,
                'color' => $piece->color->value,
                'king' => $piece->isKing(),
            ];
        }

        return $result;
    }

    public function pieceAt(string $square): ?Piece
    {
        return $this->pieces[$square] ?? null;
    }

    /** @return list<Move> */
    public function legalMoves(Color $color): array
    {
        $captures = [];
        $quietMoves = [];
        $pieces = $this->pieces;
        ksort($pieces, SORT_STRING);

        foreach ($pieces as $square => $piece) {
            if ($piece->color !== $color) {
                continue;
            }
            array_push($captures, ...$this->captureMovesFrom($square, $piece));
            array_push($quietMoves, ...$this->quietMovesFrom($square, $piece));
        }

        $moves = $captures !== [] ? $captures : $quietMoves;
        usort($moves, static fn (Move $left, Move $right): int => strcmp($left->notation(), $right->notation()));

        return $moves;
    }

    public function apply(Move $move): self
    {
        $legalMove = null;
        foreach ($this->legalMoves($move->color) as $candidate) {
            if (self::sameMove($candidate, $move)) {
                $legalMove = $candidate;
                break;
            }
        }
        if ($legalMove === null) {
            throw new \InvalidArgumentException('The move is not legal on this board.');
        }

        $pieces = $this->pieces;
        $from = $legalMove->path[0];
        $piece = $pieces[$from];
        unset($pieces[$from]);
        foreach ($legalMove->captures as $capturedSquare) {
            unset($pieces[$capturedSquare]);
        }
        $to = $legalMove->path[count($legalMove->path) - 1];
        $pieces[$to] = $legalMove->crowned ? new King($piece->color) : $piece;

        return new self($pieces);
    }

    /** @return list<Move> */
    private function quietMovesFrom(string $square, Piece $piece): array
    {
        [$file, $rank] = self::squareToCoords($square);
        $moves = [];
        foreach ($piece->directions() as [$fileDelta, $rankDelta]) {
            $targetFile = $file + $fileDelta;
            $targetRank = $rank + $rankDelta;
            if (!self::isInside($targetFile, $targetRank)) {
                continue;
            }
            $target = self::coordsToSquare($targetFile, $targetRank);
            if (!isset($this->pieces[$target])) {
                $moves[] = new Move($piece->color, [$square, $target], [], false);
            }
        }

        return $moves;
    }

    /** @return list<Move> */
    private function captureMovesFrom(string $square, Piece $piece): array
    {
        $pieces = $this->pieces;
        unset($pieces[$square]);
        $moves = [];
        $this->collectCaptures($pieces, $square, $piece, [$square], [], $moves);

        return $moves;
    }

    /**
     * @param array<string, Piece> $pieces Pieces other than the moving piece.
     * @param list<string> $path
     * @param list<string> $captures
     * @param list<Move> $moves
     */
    private function collectCaptures(
        array $pieces,
        string $square,
        Piece $piece,
        array $path,
        array $captures,
        array &$moves,
    ): void {
        [$file, $rank] = self::squareToCoords($square);
        $continued = false;

        foreach ($piece->directions() as [$fileDelta, $rankDelta]) {
            $middleFile = $file + $fileDelta;
            $middleRank = $rank + $rankDelta;
            $landingFile = $file + (2 * $fileDelta);
            $landingRank = $rank + (2 * $rankDelta);
            if (!self::isInside($landingFile, $landingRank)) {
                continue;
            }

            $middle = self::coordsToSquare($middleFile, $middleRank);
            $landing = self::coordsToSquare($landingFile, $landingRank);
            $jumped = $pieces[$middle] ?? null;
            if ($jumped === null || $jumped->color === $piece->color || isset($pieces[$landing])) {
                continue;
            }

            $continued = true;
            $remaining = $pieces;
            unset($remaining[$middle]);
            $nextPath = [...$path, $landing];
            $nextCaptures = [...$captures, $middle];
            $crowned = !$piece->isKing() && $landingRank === $piece->color->crownRank();
            if ($crowned) {
                $moves[] = new Move($piece->color, $nextPath, $nextCaptures, true);
                continue;
            }

            $this->collectCaptures($remaining, $landing, $piece, $nextPath, $nextCaptures, $moves);
        }

        if (!$continued && $captures !== []) {
            $moves[] = new Move($piece->color, $path, $captures, false);
        }
    }

    private static function sameMove(Move $left, Move $right): bool
    {
        return $left->color === $right->color
            && $left->path === $right->path
            && $left->captures === $right->captures
            && $left->crowned === $right->crowned;
    }

    /** @return array{0: int, 1: int} */
    private static function squareToCoords(string $square): array
    {
        return [ord($square[0]) - 96, (int) $square[1]];
    }

    private static function coordsToSquare(int $file, int $rank): string
    {
        return chr(96 + $file) . $rank;
    }

    private static function isInside(int $file, int $rank): bool
    {
        return $file >= 1 && $file <= 8 && $rank >= 1 && $rank <= 8;
    }

    private static function isDark(string $square): bool
    {
        [$file, $rank] = self::squareToCoords($square);

        return ($file + $rank) % 2 === 0;
    }

    private static function assertPlayableSquare(string $square): void
    {
        if (preg_match('/^[a-h][1-8]$/', $square) !== 1 || !self::isDark($square)) {
            throw new \InvalidArgumentException('Checkers pieces must occupy dark squares a1 through h8.');
        }
    }
}
