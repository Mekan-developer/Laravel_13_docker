<?php

namespace Tests\Unit\Monitoring;

use App\Monitoring\Domain\CheckExecution;
use App\Monitoring\Domain\CheckFailureReason;
use App\Monitoring\Domain\CheckResult;
use App\Monitoring\Domain\CollectorHealth;
use App\Monitoring\Domain\CollectorState;
use App\Monitoring\Domain\CollectorStopCause;
use App\Monitoring\Domain\Condition;
use App\Monitoring\Domain\ConditionOutcome;
use App\Monitoring\Domain\ConfigurationState;
use App\Monitoring\Domain\Freshness;
use App\Monitoring\Domain\Heartbeat;
use App\Monitoring\Domain\MonitoringStatus;
use App\Monitoring\Domain\StatusReason;
use App\Monitoring\Domain\StatusResolver;
use App\Monitoring\Domain\Target;
use App\Monitoring\Domain\TargetHealth;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class StatusResolverTest extends TestCase
{
    private const NOW = '2026-01-15T12:00:00+00:00';

    /**
     * @param  array<string, string>  $outcomes
     */
    #[DataProvider('conditionOutcomes')]
    public function test_conditions_decide_the_status_of_a_fresh_result(
        array $outcomes,
        MonitoringStatus $status,
        StatusReason $reason,
    ) {
        $health = $this->resolve($this->completed($outcomes));

        $this->assertSame($status, $health->status);
        $this->assertSame($reason, $health->reason);
        $this->assertSame(Freshness::Fresh, $health->freshness);
        $this->assertTrue($health->countsTowardOverall);
    }

    /**
     * The target requires "unreachable" and "slow". Any other condition is optional.
     *
     * @return array<string, array{array<string, string>, MonitoringStatus, StatusReason}>
     */
    public static function conditionOutcomes(): array
    {
        $healthy = [MonitoringStatus::Healthy, StatusReason::ConditionsMet];
        $warning = [MonitoringStatus::Warning, StatusReason::ConditionViolated];
        $critical = [MonitoringStatus::Critical, StatusReason::ConditionViolated];
        $unknown = [MonitoringStatus::Unknown, StatusReason::IncompleteResult];

        return [
            'all required ok' => [['unreachable' => 'ok', 'slow' => 'ok'], ...$healthy],
            'optional not evaluated' => [['unreachable' => 'ok', 'slow' => 'ok', 'extra' => 'not_evaluated'], ...$healthy],
            'one warning' => [['unreachable' => 'ok', 'slow' => 'warning'], ...$warning],
            'one critical' => [['unreachable' => 'critical', 'slow' => 'ok'], ...$critical],
            'critical beats warning' => [['unreachable' => 'critical', 'slow' => 'warning'], ...$critical],
            'critical beats not evaluated' => [['unreachable' => 'critical', 'slow' => 'not_evaluated'], ...$critical],
            'warning beats not evaluated' => [['unreachable' => 'not_evaluated', 'slow' => 'warning'], ...$warning],
            'optional warning counts' => [['unreachable' => 'ok', 'slow' => 'ok', 'extra' => 'warning'], ...$warning],
            'optional critical counts' => [['unreachable' => 'ok', 'slow' => 'ok', 'extra' => 'critical'], ...$critical],
            'required not evaluated' => [['unreachable' => 'ok', 'slow' => 'not_evaluated'], ...$unknown],
            'required missing' => [['unreachable' => 'ok'], ...$unknown],
            'only optional ok' => [['extra' => 'ok'], ...$unknown],
            'no conditions' => [[], ...$unknown],
        ];
    }

    public function test_a_required_target_that_is_not_configured_is_a_warning()
    {
        $health = $this->resolve(CheckExecution::pending(), $this->target(required: true, configured: false));

        $this->assertSame(MonitoringStatus::Warning, $health->status);
        $this->assertSame(StatusReason::NotConfigured, $health->reason);
        $this->assertSame(ConfigurationState::NotConfigured, $health->configuration);
        $this->assertTrue($health->countsTowardOverall);
    }

    public function test_an_optional_target_that_is_not_configured_is_left_out_of_the_overall_health()
    {
        $health = $this->resolve(CheckExecution::pending(), $this->target(required: false, configured: false));

        $this->assertSame(MonitoringStatus::Unknown, $health->status);
        $this->assertSame(StatusReason::NotConfigured, $health->reason);
        $this->assertFalse($health->countsTowardOverall);
    }

    public function test_old_results_do_not_matter_once_a_target_is_not_configured()
    {
        $health = $this->resolve(
            $this->completed(['unreachable' => 'ok', 'slow' => 'ok']),
            $this->target(required: true, configured: false),
            MonitoringStatus::Healthy,
        );

        $this->assertSame(MonitoringStatus::Warning, $health->status);
        $this->assertNull($health->freshness);
        $this->assertNull($health->lastKnownStatus);
    }

    public function test_a_configured_optional_target_counts_like_any_other()
    {
        $health = $this->resolve(
            $this->completed(['unreachable' => 'critical']),
            $this->target(required: false),
        );

        $this->assertSame(MonitoringStatus::Critical, $health->status);
        $this->assertTrue($health->countsTowardOverall);
    }

    public function test_a_pending_target_is_unknown()
    {
        $health = $this->resolve(CheckExecution::pending());

        $this->assertSame(MonitoringStatus::Unknown, $health->status);
        $this->assertSame(StatusReason::Pending, $health->reason);
        $this->assertNull($health->freshness);
        $this->assertNull($health->lastKnownStatus);
        $this->assertTrue($health->countsTowardOverall);
    }

    public function test_a_failed_check_is_unknown_and_keeps_the_previous_status()
    {
        $health = $this->resolve(
            CheckExecution::failed($this->secondsAgo(10), CheckFailureReason::Timeout),
            previousStatus: MonitoringStatus::Healthy,
        );

        $this->assertSame(MonitoringStatus::Unknown, $health->status);
        $this->assertSame(StatusReason::CheckFailed, $health->reason);
        $this->assertSame(Freshness::Fresh, $health->freshness);
        $this->assertSame(MonitoringStatus::Healthy, $health->lastKnownStatus);
    }

    #[DataProvider('observedStatuses')]
    public function test_a_stale_result_is_unknown_and_keeps_the_status_it_had(string $outcome, MonitoringStatus $lastKnown)
    {
        $health = $this->resolve($this->completed(['unreachable' => 'ok', 'slow' => $outcome], secondsAgo: 181));

        $this->assertSame(MonitoringStatus::Unknown, $health->status);
        $this->assertSame(StatusReason::Stale, $health->reason);
        $this->assertSame(Freshness::Stale, $health->freshness);
        $this->assertSame($lastKnown, $health->lastKnownStatus);
    }

    /**
     * @return array<string, array{string, MonitoringStatus}>
     */
    public static function observedStatuses(): array
    {
        return [
            'healthy' => ['ok', MonitoringStatus::Healthy],
            'warning' => ['warning', MonitoringStatus::Warning],
            'critical' => ['critical', MonitoringStatus::Critical],
        ];
    }

    #[DataProvider('ages')]
    public function test_freshness_depends_on_the_interval_of_the_target(int $interval, int $secondsAgo, Freshness $freshness)
    {
        $health = $this->resolve(
            $this->completed(['unreachable' => 'ok', 'slow' => 'ok'], $secondsAgo),
            $this->target(interval: $interval),
        );

        $this->assertSame($freshness, $health->freshness);
    }

    /**
     * @return array<string, array{int, int, Freshness}>
     */
    public static function ages(): array
    {
        return [
            'exactly three intervals' => [60, 180, Freshness::Fresh],
            'just over three intervals' => [60, 181, Freshness::Stale],
            'slow target within its interval' => [21600, 7200, Freshness::Fresh],
            'small clock difference' => [60, -5, Freshness::Fresh],
            'far in the future' => [60, -181, Freshness::Stale],
        ];
    }

    public function test_the_last_known_status_is_never_unknown()
    {
        $incomplete = $this->completed(['unreachable' => 'ok']);

        $this->assertNull($this->resolve($incomplete)->lastKnownStatus);
        $this->assertNull($this->resolve($incomplete, previousStatus: MonitoringStatus::Unknown)->lastKnownStatus);
        $this->assertSame(
            MonitoringStatus::Critical,
            $this->resolve($incomplete, previousStatus: MonitoringStatus::Critical)->lastKnownStatus,
        );
    }

    public function test_results_are_not_trusted_while_the_collector_is_stopped()
    {
        $health = $this->resolve(
            $this->completed(['unreachable' => 'ok', 'slow' => 'ok']),
            $this->target(interval: 21600),
            collector: $this->collector(CollectorState::Stopped),
        );

        $this->assertSame(MonitoringStatus::Unknown, $health->status);
        $this->assertSame(StatusReason::CollectorNotRunning, $health->reason);
        $this->assertSame(Freshness::Fresh, $health->freshness);
        $this->assertSame(MonitoringStatus::Healthy, $health->lastKnownStatus);
    }

    #[DataProvider('collectorTimes')]
    public function test_it_tells_a_stopped_scheduler_from_a_failing_collector(
        ?int $completedSecondsAgo,
        ?int $firstBeatSecondsAgo,
        ?int $lastBeatSecondsAgo,
        CollectorState $state,
        ?CollectorStopCause $cause,
        MonitoringStatus $overall,
    ) {
        $completedAt = $completedSecondsAgo === null ? null : $this->secondsAgo($completedSecondsAgo);

        $collector = $this->resolver()->resolveCollector(
            $completedAt,
            $this->heartbeat($firstBeatSecondsAgo, $lastBeatSecondsAgo),
            new DateTimeImmutable(self::NOW),
        );

        $this->assertSame($state, $collector->state);
        $this->assertSame($cause, $collector->cause);
        $this->assertSame($completedAt, $collector->lastCompletedAt);

        $this->assertSame(
            $overall,
            $this->resolver()->resolveOverall([$this->health(MonitoringStatus::Healthy)], $collector)->status,
        );
    }

    /**
     * Seconds since the last completion, the first and the last heartbeat of the scheduler.
     *
     * @return array<string, array{int|null, int|null, int|null, CollectorState, CollectorStopCause|null, MonitoringStatus}>
     */
    public static function collectorTimes(): array
    {
        $running = [CollectorState::Running, null, MonitoringStatus::Healthy];
        $never = [CollectorState::Never, null, MonitoringStatus::Unknown];
        $failing = [CollectorState::Stopped, CollectorStopCause::CollectorFailing, MonitoringStatus::Critical];
        $stopped = [CollectorState::Stopped, CollectorStopCause::SchedulerStopped, MonitoringStatus::Critical];

        return [
            'both recent' => [30, 9000, 30, ...$running],
            'collector at the limit' => [180, 9000, 30, ...$running],
            'heartbeat at the limit' => [30, 9000, 180, ...$running],
            'collector stale, scheduler alive' => [181, 9000, 30, ...$failing],
            'both stale' => [181, 9000, 181, ...$stopped],
            'collector recent, heartbeat stale' => [30, 9000, 181, ...$stopped],
            'heartbeat far in the future' => [30, 9000, -181, ...$stopped],
            'no heartbeat, never completed' => [null, null, null, ...$never],
            'no heartbeat, collector recent' => [30, null, null, ...$never],
            'no heartbeat, collector stale' => [181, null, null, ...$never],
            'never completed, first heartbeat just now' => [null, 0, 0, ...$never],
            'never completed, waiting at the limit' => [null, 180, 30, ...$never],
            'never completed for three intervals' => [null, 181, 30, ...$failing],
            'never completed, scheduler stopped' => [null, 9000, 181, ...$stopped],
        ];
    }

    /**
     * The collector is given ten minutes here, the scheduler still three.
     */
    public function test_the_scheduler_limit_does_not_depend_on_the_collector_interval()
    {
        $resolver = new StatusResolver(
            staleAfterIntervals: 2,
            collectorIntervalSeconds: 300,
            schedulerStaleAfterSeconds: 180,
        );
        $now = new DateTimeImmutable(self::NOW);

        $this->assertSame(
            CollectorState::Running,
            $resolver->resolveCollector($this->secondsAgo(600), $this->heartbeat(9000, 180), $now)->state,
        );
        $this->assertSame(
            CollectorStopCause::SchedulerStopped,
            $resolver->resolveCollector($this->secondsAgo(600), $this->heartbeat(9000, 181), $now)->cause,
        );
        $this->assertSame(
            CollectorStopCause::CollectorFailing,
            $resolver->resolveCollector($this->secondsAgo(601), $this->heartbeat(9000, 180), $now)->cause,
        );
    }

    /**
     * @param  list<string>  $statuses
     */
    #[DataProvider('overallStatuses')]
    public function test_the_overall_status_is_the_worst_one(
        array $statuses,
        CollectorState $collector,
        MonitoringStatus $expected,
    ) {
        $overall = $this->resolver()->resolveOverall(
            array_map(fn (string $status) => $this->health(MonitoringStatus::from($status)), $statuses),
            $this->collector($collector),
        );

        $this->assertSame($expected, $overall->status);
    }

    /**
     * @return array<string, array{list<string>, CollectorState, MonitoringStatus}>
     */
    public static function overallStatuses(): array
    {
        $running = CollectorState::Running;

        return [
            'all healthy' => [['healthy', 'healthy'], $running, MonitoringStatus::Healthy],
            'unknown beats healthy' => [['healthy', 'unknown'], $running, MonitoringStatus::Unknown],
            'warning beats unknown' => [['unknown', 'warning', 'healthy'], $running, MonitoringStatus::Warning],
            'critical beats everything' => [['healthy', 'unknown', 'warning', 'critical'], $running, MonitoringStatus::Critical],
            'no targets' => [[], $running, MonitoringStatus::Unknown],
            'stopped collector' => [['unknown', 'unknown'], CollectorState::Stopped, MonitoringStatus::Critical],
            'stopped collector without targets' => [[], CollectorState::Stopped, MonitoringStatus::Critical],
            'first installation' => [['unknown'], CollectorState::Never, MonitoringStatus::Unknown],
            'never collected, target not configured' => [['unknown', 'warning'], CollectorState::Never, MonitoringStatus::Warning],
        ];
    }

    public function test_overall_counts_leave_out_optional_targets_that_are_not_configured()
    {
        $overall = $this->resolver()->resolveOverall([
            $this->health(MonitoringStatus::Healthy),
            $this->health(MonitoringStatus::Healthy),
            $this->health(MonitoringStatus::Warning),
            $this->health(MonitoringStatus::Unknown),
            $this->health(MonitoringStatus::Unknown, counts: false),
        ], $this->collector(CollectorState::Running));

        $this->assertSame(['healthy' => 2, 'warning' => 1, 'critical' => 0, 'unknown' => 1], $overall->counts);
        $this->assertSame(1, $overall->notConfigured);
    }

    public function test_having_only_optional_targets_that_are_not_configured_is_not_healthy()
    {
        $overall = $this->resolver()->resolveOverall(
            [$this->health(MonitoringStatus::Unknown, counts: false)],
            $this->collector(CollectorState::Running),
        );

        $this->assertSame(MonitoringStatus::Unknown, $overall->status);
    }

    #[DataProvider('invalidSettings')]
    public function test_freshness_settings_must_be_positive(int $intervals, int $collector, int $scheduler)
    {
        $this->expectException(InvalidArgumentException::class);

        new StatusResolver($intervals, $collector, $scheduler);
    }

    /**
     * @return array<string, array{int, int, int}>
     */
    public static function invalidSettings(): array
    {
        return [
            'intervals' => [0, 60, 180],
            'collector interval' => [3, 0, 180],
            'scheduler limit' => [3, 60, 0],
        ];
    }

    private function resolve(
        CheckExecution $execution,
        ?Target $target = null,
        ?MonitoringStatus $previousStatus = null,
        ?CollectorHealth $collector = null,
    ): TargetHealth {
        return $this->resolver()->resolveTarget(
            $target ?? $this->target(),
            $execution,
            $previousStatus,
            $collector ?? $this->collector(CollectorState::Running),
            new DateTimeImmutable(self::NOW),
        );
    }

    private function resolver(): StatusResolver
    {
        return new StatusResolver(
            staleAfterIntervals: 3,
            collectorIntervalSeconds: 60,
            schedulerStaleAfterSeconds: 180,
        );
    }

    private function heartbeat(?int $firstSecondsAgo, ?int $lastSecondsAgo): ?Heartbeat
    {
        return $firstSecondsAgo === null || $lastSecondsAgo === null
            ? null
            : new Heartbeat($this->secondsAgo($firstSecondsAgo), $this->secondsAgo($lastSecondsAgo));
    }

    private function target(bool $required = true, bool $configured = true, int $interval = 60): Target
    {
        return new Target(
            id: 'example',
            name: 'Example',
            type: 'Service',
            icon: 'server',
            group: 'services',
            required: $required,
            check: $configured ? FakeCheck::class : null,
            intervalSeconds: $interval,
            requiredConditions: ['unreachable', 'slow'],
        );
    }

    /**
     * @param  array<string, string>  $outcomes
     */
    private function completed(array $outcomes, int $secondsAgo = 10): CheckExecution
    {
        $conditions = [];

        foreach ($outcomes as $key => $outcome) {
            $conditions[] = new Condition($key, ConditionOutcome::from($outcome));
        }

        return CheckExecution::completed($this->secondsAgo($secondsAgo), new CheckResult($conditions));
    }

    private function collector(CollectorState $state): CollectorHealth
    {
        return new CollectorHealth($state, null, null);
    }

    private function health(MonitoringStatus $status, bool $counts = true): TargetHealth
    {
        return new TargetHealth(
            $status,
            StatusReason::ConditionsMet,
            ConfigurationState::Configured,
            Freshness::Fresh,
            null,
            $counts,
        );
    }

    private function secondsAgo(int $seconds): DateTimeImmutable
    {
        return (new DateTimeImmutable(self::NOW))->modify((-$seconds).' seconds');
    }
}
