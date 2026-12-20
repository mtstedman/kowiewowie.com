<?php

declare(strict_types=1);

namespace Wowie\Api\Checkers;

final class Man extends Piece
{
    public function directions(): array
    {
        return [
            [-1, $this->color->forward()],
            [1, $this->color->forward()],
        ];
    }

    public function isKing(): bool
    {
        return false;
    }
}
