<?php

declare(strict_types=1);

namespace Wowie\Api\Clue;

interface Card
{
    public function id(): string;

    public function label(): string;

    public function category(): string;
}
