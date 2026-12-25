<?php

declare(strict_types=1);

namespace Wowie\Api\Mahjong;

enum MeldType: string
{
    case Chow = 'chow';
    case Pung = 'pung';
    case Kong = 'kong';
}
