<?php

declare(strict_types=1);

namespace App\Monitoring\Domain;

use DateTimeImmutable;

/**
 * Everything that is stored about the current state of a target. Whether it is
 * still up to date is decided by StatusResolver when it is read.
 */
final readonly class TargetState
{
    /**
     * @param  MonitoringStatus|null  $lastKnownStatus  Never "unknown". Null when nothing was ever known.
     */
    public function __construct(
        public string $targetId,
        public string $runId,
        public CheckExecution $execution,
        public ?MonitoringStatus $lastKnownStatus,
        public ?DateTimeImmutable $lastHealthyAt,
    ) {}
}
