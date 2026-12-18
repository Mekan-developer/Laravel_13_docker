<?php

declare(strict_types=1);

namespace App\Monitoring\Checks;

use App\Monitoring\Domain\CheckResult;
use App\Monitoring\Domain\Condition;
use App\Monitoring\Domain\ConditionOutcome;
use App\Monitoring\Domain\HeartbeatComponent;
use App\Monitoring\Domain\HeartbeatStore;
use App\Monitoring\Domain\Target;
use Illuminate\Contracts\Cache\Factory;
use Illuminate\Contracts\Config\Repository;

/**
 * The limit is "monitoring.scheduler.stale_after", which also decides whether
 * the collector counts as stopped. While the schedule is paused only the tasks
 * of the monitoring run, so the heartbeat alone would look healthy.
 */
final class SchedulerCheck extends HeartbeatCheck
{
    public function __construct(
        private readonly HeartbeatStore $heartbeats,
        private readonly Factory $cache,
        private readonly Repository $config,
    ) {}

    protected function observe(Target $target): CheckResult
    {
        $heartbeat = $this->heartbeats->find(HeartbeatComponent::Scheduler);

        // The key of Laravel's "schedule:pause", in the store of RunScheduleCommand.
        $paused = $this->cache->store($this->config->get('cache.schedule_store'))->get('illuminate:schedule:paused', false);

        return new CheckResult([
            new Condition('heartbeat_stale', match (true) {
                $heartbeat === null => ConditionOutcome::NotEvaluated,
                $this->isOlderThan($this->config->get('monitoring.scheduler.stale_after'), $heartbeat->lastBeatAt) => ConditionOutcome::Critical,
                default => ConditionOutcome::Ok,
            }),
            new Condition('paused', $paused ? ConditionOutcome::Warning : ConditionOutcome::Ok),
        ], [$this->lastHeartbeat($heartbeat)]);
    }
}
