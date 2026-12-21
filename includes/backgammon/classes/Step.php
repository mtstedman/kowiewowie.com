<?php

declare(strict_types=1);

namespace Wowie\Api\Backgammon;

final class Step
{
    public function __construct(
        public readonly int|string $from,
        public readonly int|string $to,
        public readonly int $die,
        public readonly bool $hit = false,
    ) {
        if (!(is_int($from) && $from >= 1 && $from <= 24) && $from !== 'bar') {
            throw new \InvalidArgumentException('A step must begin on point 1 through 24 or the bar.');
        }
        if (!(is_int($to) && $to >= 1 && $to <= 24) && $to !== 'off') {
            throw new \InvalidArgumentException('A step must end on point 1 through 24 or off.');
        }
        if ($die < 1 || $die > 6) {
            throw new \InvalidArgumentException('A die must be between 1 and 6.');
        }
    }

    /** @param array{from: int|string, to: int|string, die: int, hit: bool} $data */
    public static function fromArray(array $data): self
    {
        return new self($data['from'], $data['to'], $data['die'], $data['hit']);
    }

    /** @return array{from: int|string, to: int|string, die: int, hit: bool} */
    public function toArray(): array
    {
        return [
            'from' => $this->from,
            'to' => $this->to,
            'die' => $this->die,
            'hit' => $this->hit,
        ];
    }
}
