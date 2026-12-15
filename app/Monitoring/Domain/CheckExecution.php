<?php

declare(strict_types=1);

namespace App\Monitoring\Domain;

use DateTimeImmutable;

/**
 * The latest attempt to run a check. It says nothing about the health of the
 * target or about how old the attempt is.
 */
final readonly class CheckExecution
{
    private function __construct(
        public ExecutionState $state,
        public ?DateTimeImmutable $attemptedAt,
        public ?CheckResult $result,
        public ?CheckFailureReason $failureReason,
    ) {}

    public static function pending(): self
    {
        return new self(ExecutionState::Pending, null, null, null);
    }

    public static function completed(DateTimeImmutable $at, CheckResult $result): self
    {
        return new self(ExecutionState::Completed, $at, $result, null);
    }

    public static function failed(DateTimeImmutable $at, CheckFailureReason $reason): self
    {
        return new self(ExecutionState::Failed, $at, null, $reason);
    }
}
