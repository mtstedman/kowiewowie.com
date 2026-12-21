<?php

declare(strict_types=1);

namespace Wowie\Api\Clue;

final class CaseFile
{
    public function __construct(
        public readonly Suspect $suspect,
        public readonly Weapon $weapon,
        public readonly Room $room,
    ) {
    }

    public function matches(Suspect $suspect, Weapon $weapon, Room $room): bool
    {
        return $this->suspect === $suspect
            && $this->weapon === $weapon
            && $this->room === $room;
    }

    /** @return array{suspect: string, weapon: string, room: string} */
    public function toState(): array
    {
        return [
            'suspect' => $this->suspect->value,
            'weapon' => $this->weapon->value,
            'room' => $this->room->value,
        ];
    }

    /** @param array<string, mixed> $state */
    public static function fromState(array $state): self
    {
        return new self(
            Suspect::from((string) ($state['suspect'] ?? '')),
            Weapon::from((string) ($state['weapon'] ?? '')),
            Room::from((string) ($state['room'] ?? '')),
        );
    }
}
