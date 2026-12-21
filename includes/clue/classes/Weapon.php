<?php

declare(strict_types=1);

namespace Wowie\Api\Clue;

enum Weapon: string implements Card
{
    case Candlestick = 'candlestick';
    case Dagger = 'dagger';
    case LeadPipe = 'lead_pipe';
    case Revolver = 'revolver';
    case Rope = 'rope';
    case Wrench = 'wrench';

    public function id(): string
    {
        return $this->value;
    }

    public function label(): string
    {
        return match ($this) {
            self::Candlestick => 'Candlestick',
            self::Dagger => 'Dagger',
            self::LeadPipe => 'Lead Pipe',
            self::Revolver => 'Revolver',
            self::Rope => 'Rope',
            self::Wrench => 'Wrench',
        };
    }

    public function category(): string
    {
        return 'weapon';
    }
}
