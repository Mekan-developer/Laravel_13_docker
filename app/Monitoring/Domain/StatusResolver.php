<?php

declare(strict_types=1);

namespace App\Monitoring\Domain;

use DateTimeImmutable;
use InvalidArgumentException;

/**
 * The only place that decides a monitoring status.
 *
 * Healthy is always the last resort: every path that lacks trustworthy
 * information ends in another status first.
 */
final readonly class StatusResolver
{
    /**
     * @param  int  $staleAfterIntervals  How many intervals may pass before data is stale.
     * @param  int  $collectorIntervalSeconds  How often the collector is expected to complete.
     * @param  int  $schedulerStaleAfterSeconds  How old the scheduler heartbeat may get, whatever the collector interval is.
     */
    public function __construct(
        private int $staleAfterIntervals,
        private int $collectorIntervalSeconds,
        private int $schedulerStaleAfterSeconds,
    ) {
        if ($staleAfterIntervals < 1 || $collectorIntervalSeconds < 1 || $schedulerStaleAfterSeconds < 1) {
            throw new InvalidArgumentException('Freshness settings must be at least one.');
        }
    }

    /**
     * The scheduler comes first: nothing starts the collector without it, so a
     * recent result must not hide that it stopped.
     *
     * @param  DateTimeImmutable|null  $lastCompletedAt  When the collector last completed successfully.
     */
    public function resolveCollector(
        ?DateTimeImmutable $lastCompletedAt,
        ?Heartbeat $scheduler,
        DateTimeImmutable $now,
    ): CollectorHealth {
        if ($scheduler === null) {
            return new CollectorHealth(CollectorState::Never, null, $lastCompletedAt);
        }

        if ($this->isOlderThan($this->schedulerStaleAfterSeconds, $scheduler->lastBeatAt, $now)) {
            return new CollectorHealth(CollectorState::Stopped, CollectorStopCause::SchedulerStopped, $lastCompletedAt);
        }

        // A collector that never completed is given the same time, from the first heartbeat on.
        $waitingSince = $lastCompletedAt ?? $scheduler->firstBeatAt;

        if ($this->freshness($waitingSince, $this->collectorIntervalSeconds, $now) === Freshness::Stale) {
            return new CollectorHealth(CollectorState::Stopped, CollectorStopCause::CollectorFailing, $lastCompletedAt);
        }

        return new CollectorHealth(
            $lastCompletedAt === null ? CollectorState::Never : CollectorState::Running,
            null,
            $lastCompletedAt,
        );
    }

    /**
     * @param  MonitoringStatus|null  $previousStatus  The last status known before this execution, if any.
     */
    public function resolveTarget(
        Target $target,
        CheckExecution $execution,
        ?MonitoringStatus $previousStatus,
        CollectorHealth $collector,
        DateTimeImmutable $now,
    ): TargetHealth {
        if ($target->configuration === ConfigurationState::NotConfigured) {
            return new TargetHealth(
                status: $target->required ? MonitoringStatus::Warning : MonitoringStatus::Unknown,
                reason: StatusReason::NotConfigured,
                configuration: $target->configuration,
                freshness: null,
                lastKnownStatus: null,
                countsTowardOverall: $target->required,
            );
        }

        $freshness = $execution->attemptedAt === null
            ? null
            : $this->freshness($execution->attemptedAt, $target->intervalSeconds, $now);

        [$observedStatus, $observedReason] = $execution->result === null
            ? [MonitoringStatus::Unknown, StatusReason::CheckFailed]
            : $this->evaluate($target, $execution->result);

        [$status, $reason] = match (true) {
            $execution->state === ExecutionState::Pending => [MonitoringStatus::Unknown, StatusReason::Pending],
            $collector->state !== CollectorState::Running => [MonitoringStatus::Unknown, StatusReason::CollectorNotRunning],
            $freshness === Freshness::Stale => [MonitoringStatus::Unknown, StatusReason::Stale],
            default => [$observedStatus, $observedReason],
        };

        return new TargetHealth(
            status: $status,
            reason: $reason,
            configuration: $target->configuration,
            freshness: $freshness,
            lastKnownStatus: $this->known($observedStatus) ?? $this->known($previousStatus),
            countsTowardOverall: true,
        );
    }

    /**
     * @param  list<TargetHealth>  $targets
     */
    public function resolveOverall(array $targets, CollectorHealth $collector): OverallHealth
    {
        $counts = ['healthy' => 0, 'warning' => 0, 'critical' => 0, 'unknown' => 0];
        $notConfigured = 0;

        foreach ($targets as $target) {
            if ($target->countsTowardOverall) {
                $counts[$target->status->value]++;
            } else {
                $notConfigured++;
            }
        }

        $status = match (true) {
            $counts['critical'] > 0, $collector->state === CollectorState::Stopped => MonitoringStatus::Critical,
            $counts['warning'] > 0 => MonitoringStatus::Warning,
            $counts['unknown'] > 0, $collector->state === CollectorState::Never => MonitoringStatus::Unknown,
            $counts['healthy'] > 0 => MonitoringStatus::Healthy,
            default => MonitoringStatus::Unknown,
        };

        return new OverallHealth($status, $counts, $notConfigured);
    }

    /**
     * @return array{MonitoringStatus, StatusReason}
     */
    private function evaluate(Target $target, CheckResult $result): array
    {
        $outcomes = array_map(fn (Condition $condition) => $condition->outcome, $result->conditions);

        if (in_array(ConditionOutcome::Critical, $outcomes, true)) {
            return [MonitoringStatus::Critical, StatusReason::ConditionViolated];
        }

        if (in_array(ConditionOutcome::Warning, $outcomes, true)) {
            return [MonitoringStatus::Warning, StatusReason::ConditionViolated];
        }

        foreach ($target->requiredConditions as $key) {
            if (($outcomes[$key] ?? ConditionOutcome::NotEvaluated) !== ConditionOutcome::Ok) {
                return [MonitoringStatus::Unknown, StatusReason::IncompleteResult];
            }
        }

        return [MonitoringStatus::Healthy, StatusReason::ConditionsMet];
    }

    private function freshness(DateTimeImmutable $at, int $intervalSeconds, DateTimeImmutable $now): Freshness
    {
        return $this->isOlderThan($intervalSeconds * $this->staleAfterIntervals, $at, $now)
            ? Freshness::Stale
            : Freshness::Fresh;
    }

    /**
     * A timestamp from the future is judged by its distance too. Otherwise a
     * clock that was once wrong would keep old data fresh indefinitely.
     */
    private function isOlderThan(int $seconds, DateTimeImmutable $at, DateTimeImmutable $now): bool
    {
        return abs($now->getTimestamp() - $at->getTimestamp()) > $seconds;
    }

    private function known(?MonitoringStatus $status): ?MonitoringStatus
    {
        return $status === MonitoringStatus::Unknown ? null : $status;
    }
}
