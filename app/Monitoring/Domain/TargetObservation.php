<?php

declare(strict_types=1);

namespace App\Monitoring\Domain;

use InvalidArgumentException;

/**
 * What one run of the collector found out about one target.
 */
final readonly class TargetObservation
{
    /**
     * @param  MonitoringStatus  $status  The status of this execution alone, resolved by StatusResolver.
     */
    public function __construct(
        public string $targetId,
        public CheckExecution $execution,
        public MonitoringStatus $status,
    ) {
        if ($execution->attemptedAt === null) {
            throw new InvalidArgumentException("The target [{$targetId}] has not been checked, so there is nothing to store.");
        }

        if ($execution->result === null && $status !== MonitoringStatus::Unknown) {
            throw new InvalidArgumentException("The check of target [{$targetId}] failed, so its status must be unknown.");
        }
    }
}
