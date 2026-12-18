<?php

declare(strict_types=1);

namespace App\Monitoring\Checks;

use App\Monitoring\Domain\CheckFailed;
use App\Monitoring\Domain\CheckFailureReason;
use App\Monitoring\Domain\CheckResult;
use App\Monitoring\Domain\Condition;
use App\Monitoring\Domain\ConditionOutcome;
use App\Monitoring\Domain\HeartbeatComponent;
use App\Monitoring\Domain\HeartbeatStore;
use App\Monitoring\Domain\Target;
use Illuminate\Contracts\Foundation\Application;

/**
 * Thresholds:
 *   heartbeat_age  Seconds since the last heartbeat. Only "critical" is used.
 *
 * All workers share one heartbeat, so a single one that stopped is not noticed
 * while another one is alive. A job that runs longer than the limit makes the
 * heartbeat of its worker stale.
 */
final class QueueWorkerCheck extends HeartbeatCheck
{
    public function __construct(
        private readonly HeartbeatStore $heartbeats,
        private readonly Application $app,
    ) {}

    protected function observe(Target $target): CheckResult
    {
        $limit = ($target->thresholds['heartbeat_age'] ?? null)?->critical;

        if ($limit === null) {
            throw new CheckFailed(CheckFailureReason::InternalError);
        }

        $heartbeat = $this->heartbeats->find(HeartbeatComponent::Queue);

        return new CheckResult([
            new Condition('heartbeat_stale', match (true) {
                $heartbeat !== null && ! $this->isOlderThan($limit, $heartbeat->lastBeatAt) => ConditionOutcome::Ok,
                // Workers are silent then, whether they are alive or not.
                $this->app->isDownForMaintenance() => ConditionOutcome::NotEvaluated,
                $heartbeat !== null => ConditionOutcome::Critical,
                $target->required && $this->schedulerStartedBefore($limit) => ConditionOutcome::Critical,
                default => ConditionOutcome::NotEvaluated,
            }),
        ], [$this->lastHeartbeat($heartbeat)]);
    }

    /**
     * A worker that never reported gets the same time, from the first sign of
     * the scheduler on. Nothing else tells since when it should be running.
     */
    private function schedulerStartedBefore(int|float $seconds): bool
    {
        $scheduler = $this->heartbeats->find(HeartbeatComponent::Scheduler);

        return $scheduler !== null && $this->isOlderThan($seconds, $scheduler->firstBeatAt);
    }
}
