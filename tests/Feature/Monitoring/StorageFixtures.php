<?php

namespace Tests\Feature\Monitoring;

use App\Monitoring\Domain\CheckExecution;
use App\Monitoring\Domain\CheckFailureReason;
use App\Monitoring\Domain\CheckResult;
use App\Monitoring\Domain\Condition;
use App\Monitoring\Domain\ConditionOutcome;
use App\Monitoring\Domain\HeartbeatStore;
use App\Monitoring\Domain\MonitoringStatus;
use App\Monitoring\Domain\TargetObservation;
use App\Monitoring\Domain\TargetStateStore;
use DateTimeImmutable;

trait StorageFixtures
{
    private const RUN = '0197a5b0-0000-7000-8000-000000000001';

    private const LATER_RUN = '0197a5b0-0000-7000-8000-000000000002';

    private const NOW = '2026-01-15T12:00:00.123456+00:00';

    private function heartbeats(): HeartbeatStore
    {
        return $this->app->make(HeartbeatStore::class);
    }

    private function states(): TargetStateStore
    {
        return $this->app->make(TargetStateStore::class);
    }

    private function time(string $offset = '+0 seconds'): DateTimeImmutable
    {
        return (new DateTimeImmutable(self::NOW))->modify($offset);
    }

    private function healthy(string $targetId, string $offset = '+0 seconds'): TargetObservation
    {
        return new TargetObservation(
            $targetId,
            CheckExecution::completed($this->time($offset), new CheckResult([
                new Condition('unreachable', ConditionOutcome::Ok),
            ])),
            MonitoringStatus::Healthy,
        );
    }

    private function failed(string $targetId, string $offset = '+0 seconds'): TargetObservation
    {
        return new TargetObservation(
            $targetId,
            CheckExecution::failed($this->time($offset), CheckFailureReason::Timeout),
            MonitoringStatus::Unknown,
        );
    }
}
