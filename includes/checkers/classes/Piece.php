<?php

declare(strict_types=1);

namespace Wowie\Api\Checkers;

abstract class Piece
{
    final public function __construct(public readonly Color $color)
    {
    }

    /** @return list<array{0: int, 1: int}> */
    abstract public function directions(): array;

    abstract public function isKing(): bool;
}
