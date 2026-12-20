<?php

declare(strict_types=1);

namespace Wowie\Api\Checkers;

final class King extends Piece
{
    public function directions(): array
    {
        return [
            [-1, -1],
            [1, -1],
            [-1, 1],
            [1, 1],
        ];
    }

    public function isKing(): bool
    {
        return true;
    }
}
