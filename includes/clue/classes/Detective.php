<?php

declare(strict_types=1);

namespace Wowie\Api\Clue;

final class Detective
{
    public const ACTIVE = 'active';
    public const ELIMINATED = 'eliminated';
    public const LEFT = 'left';

    /** @var list<Card> */
    private array $hand;

    /**
     * @param list<Card> $hand
     */
    public function __construct(
        public readonly int $seat,
        public readonly Suspect $suspect,
        array $hand = [],
        private string $status = self::ACTIVE,
        private bool $summoned = false,
    ) {
        $this->hand = array_values($hand);
        if (!in_array($this->status, [self::ACTIVE, self::ELIMINATED, self::LEFT], true)) {
            throw new \InvalidArgumentException('Invalid detective status.');
        }
        foreach ($this->hand as $card) {
            if (!$card instanceof Card) {
                throw new \InvalidArgumentException('Every hand entry must be a Clue card.');
            }
        }
    }

    /** @param array<string, mixed> $state */
    public static function fromState(array $state): self
    {
        $hand = [];
        foreach (is_array($state['hand'] ?? null) ? $state['hand'] : [] as $cardId) {
            $hand[] = self::cardFromId((string) $cardId);
        }

        return new self(
            (int) ($state['seat'] ?? 0),
            Suspect::from((string) ($state['suspect'] ?? '')),
            $hand,
            (string) ($state['status'] ?? self::ACTIVE),
            (bool) ($state['summoned'] ?? false),
        );
    }

    /** @return array{seat: int, suspect: string, hand: list<string>, status: string, summoned: bool} */
    public function toState(): array
    {
        return [
            'seat' => $this->seat,
            'suspect' => $this->suspect->value,
            'hand' => array_map(static fn (Card $card): string => $card->id(), $this->hand),
            'status' => $this->status,
            'summoned' => $this->summoned,
        ];
    }

    /** @return list<Card> */
    public function hand(): array
    {
        return $this->hand;
    }

    /** @return list<string> */
    public function cardIds(): array
    {
        return array_map(static fn (Card $card): string => $card->id(), $this->hand);
    }

    public function status(): string
    {
        return $this->status;
    }

    public function isActive(): bool
    {
        return $this->status === self::ACTIVE;
    }

    public function isPresent(): bool
    {
        return $this->status !== self::LEFT;
    }

    public function isSummoned(): bool
    {
        return $this->summoned;
    }

    public function addCard(Card $card): void
    {
        $this->hand[] = $card;
    }

    public function hasCard(string $cardId): bool
    {
        foreach ($this->hand as $card) {
            if ($card->id() === $cardId) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> */
    public function matchingCards(Suspect $suspect, Weapon $weapon, Room $room): array
    {
        $matchingIds = [$suspect->value => true, $weapon->value => true, $room->value => true];
        $matches = [];
        foreach ($this->hand as $card) {
            if (isset($matchingIds[$card->id()])) {
                $matches[] = $card->id();
            }
        }

        return $matches;
    }

    public function summon(): void
    {
        $this->summoned = true;
    }

    public function clearSummoned(): void
    {
        $this->summoned = false;
    }

    public function eliminate(): void
    {
        if ($this->status === self::ACTIVE) {
            $this->status = self::ELIMINATED;
        }
    }

    public function leave(): void
    {
        $this->status = self::LEFT;
        $this->summoned = false;
    }

    private static function cardFromId(string $cardId): Card
    {
        return Suspect::tryFrom($cardId)
            ?? Weapon::tryFrom($cardId)
            ?? Room::tryFrom($cardId)
            ?? throw new \UnexpectedValueException('Unknown Clue card: ' . $cardId);
    }
}
