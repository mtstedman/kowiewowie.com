<?php

declare(strict_types=1);

namespace Wowie\Api\Backgammon;

final class BackgammonRuleException extends \InvalidArgumentException
{
    private readonly string $ruleCode;

    public function __construct(string $ruleCode, string $message)
    {
        $this->ruleCode = $ruleCode;
        parent::__construct($message);
    }

    public function ruleCode(): string
    {
        return $this->ruleCode;
    }
}
