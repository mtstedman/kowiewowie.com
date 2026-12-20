<?php

declare(strict_types=1);

namespace Wowie\Api\Checkers;

use DateTimeImmutable;
use InvalidArgumentException;

final class PlayClock
{
    public function __construct(
        public readonly int $blackMilliseconds,
        public readonly int $redMilliseconds,
        public readonly ?Color $runningColor,
        public readonly DateTimeImmutable $asOf,
    ) {
        if ($blackMilliseconds < 0 || $redMilliseconds < 0) {
            throw new InvalidArgumentException('Clock totals cannot be negative.');
        }
    }

    /** @param array<string, mixed> $gameRow */
    public static function fromGame(array $gameRow, Color|string $sideToMove, DateTimeImmutable $asOf): self
    {
        $black = max(0, (int) ($gameRow['black_clock_ms'] ?? 0));
        $red = max(0, (int) ($gameRow['red_clock_ms'] ?? 0));
        $runningColor = null;
        $startedAt = $gameRow['clock_turn_started_at'] ?? null;

        if ((string) ($gameRow['status'] ?? '') === 'active' && $startedAt !== null && trim((string) $startedAt) !== '') {
            $runningColor = $sideToMove instanceof Color ? $sideToMove : Color::from($sideToMove);
            $started = new DateTimeImmutable((string) $startedAt);
            $elapsedMicroseconds = (((int) $asOf->format('U')) - ((int) $started->format('U'))) * 1_000_000
                + ((int) $asOf->format('u')) - ((int) $started->format('u'));
            $elapsedMilliseconds = max(0, intdiv($elapsedMicroseconds, 1000));
            if ($runningColor === Color::Black) {
                $black += $elapsedMilliseconds;
            } else {
                $red += $elapsedMilliseconds;
            }
        }

        return new self($black, $red, $runningColor, $asOf);
    }

    /** @return array{black_ms: int, red_ms: int, running_color: ?string, as_of: string} */
    public function toArray(): array
    {
        return [
            'black_ms' => $this->blackMilliseconds,
            'red_ms' => $this->redMilliseconds,
            'running_color' => $this->runningColor?->value,
            'as_of' => $this->asOf->format('Y-m-d\TH:i:s.vP'),
        ];
    }
}
