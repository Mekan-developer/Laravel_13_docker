<?php

declare(strict_types=1);

namespace App\Monitoring\Domain;

use DateTimeImmutable;

/**
 * Whether results are still being collected. Produced by StatusResolver.
 */
final readonly class CollectorHealth
{
    public function __construct(
        public CollectorState $state,
        public ?CollectorStopCause $cause,
        public ?DateTimeImmutable $lastCompletedAt,
    ) {}
}
