<?php

declare(strict_types=1);

namespace Wowie\Api\Clue;

final class ClueRuleException extends \InvalidArgumentException
{
    public function __construct(
        public readonly string $ruleCode,
        string $message,
    ) {
        parent::__construct($message);
    }

    public function ruleCode(): string
    {
        return $this->ruleCode;
    }
}
