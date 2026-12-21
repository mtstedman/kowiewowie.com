<?php

declare(strict_types=1);

namespace Wowie\Api\GuessWho;

abstract class Question
{
    protected function __construct(
        public readonly string $id,
        public readonly string $category,
        public readonly string $label,
    ) {
    }

    abstract public function matches(Character $character): bool;

    /** @return array{id: string, category: string, label: string} */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'category' => $this->category,
            'label' => $this->label,
        ];
    }
}
