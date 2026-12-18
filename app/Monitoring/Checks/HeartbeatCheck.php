<?php

declare(strict_types=1);

namespace App\Monitoring\Checks;

use App\Monitoring\Domain\Heartbeat;
use App\Monitoring\Domain\Metric;
use App\Monitoring\Domain\MetricUnavailableReason;
use App\Monitoring\Domain\TimestampDisplay;
use DateTimeImmutable;
use Illuminate\Support\Facades\Date;

/**
 * A heartbeat proves that a component is alive, not that its work succeeds.
 */
abstract class HeartbeatCheck extends InfrastructureCheck
{
    /**
     * Like StatusResolver, it does not trust a time from the future either.
     */
    protected function isOlderThan(int|float $seconds, DateTimeImmutable $at): bool
    {
        return abs(Date::now()->getTimestamp() - $at->getTimestamp()) > $seconds;
    }

    protected function lastHeartbeat(?Heartbeat $heartbeat): Metric
    {
        return $heartbeat === null
            ? Metric::unavailable('last_heartbeat', MetricUnavailableReason::NotCollected)
            : Metric::timestamp('last_heartbeat', $heartbeat->lastBeatAt, TimestampDisplay::Since);
    }
}
