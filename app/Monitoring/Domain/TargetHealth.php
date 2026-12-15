<?php

declare(strict_types=1);

namespace App\Monitoring\Domain;

/**
 * The resolved state of one target. Produced by StatusResolver.
 */
final readonly class TargetHealth
{
    public function __construct(
        public MonitoringStatus $status,
        public StatusReason $reason,
        public ConfigurationState $configuration,
        public ?Freshness $freshness,
        public ?MonitoringStatus $lastKnownStatus,
        public bool $countsTowardOverall,
    ) {}
}
