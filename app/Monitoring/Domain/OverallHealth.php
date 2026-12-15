<?php

declare(strict_types=1);

namespace App\Monitoring\Domain;

/**
 * The resolved state of the whole infrastructure. Produced by StatusResolver.
 */
final readonly class OverallHealth
{
    /**
     * @param  array{healthy: int, warning: int, critical: int, unknown: int}  $counts
     * @param  int  $notConfigured  Optional targets that are not configured. They are not part of the counts.
     */
    public function __construct(
        public MonitoringStatus $status,
        public array $counts,
        public int $notConfigured,
    ) {}
}
