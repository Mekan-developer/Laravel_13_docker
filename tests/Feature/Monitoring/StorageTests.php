<?php

namespace Tests\Feature\Monitoring;

use App\Monitoring\Domain\CheckExecution;
use App\Monitoring\Domain\CheckFailureReason;
use App\Monitoring\Domain\CheckResult;
use App\Monitoring\Domain\ExecutionState;
use App\Monitoring\Domain\HeartbeatComponent;
use App\Monitoring\Domain\Metric;
use App\Monitoring\Domain\MonitoringStatus;
use App\Monitoring\Domain\TargetObservation;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\Unit\Monitoring\ResultSerializerTest;

/**
 * What the stores promise on every database.
 */
trait StorageTests
{
    use StorageFixtures;

    public function test_a_component_that_never_reported_has_no_heartbeat()
    {
        $this->assertNull($this->heartbeats()->find(HeartbeatComponent::Scheduler));
        $this->assertSame([], $this->states()->all());
    }

    public function test_a_heartbeat_keeps_the_first_beat_and_moves_the_last_one()
    {
        $this->heartbeats()->record(HeartbeatComponent::Scheduler, $this->time('-60 seconds'));
        $this->heartbeats()->record(HeartbeatComponent::Scheduler, $this->time());
        $this->heartbeats()->record(HeartbeatComponent::Queue, $this->time('-5 seconds'));

        $scheduler = $this->heartbeats()->find(HeartbeatComponent::Scheduler);

        $this->assertEquals($this->time('-60 seconds'), $scheduler?->firstBeatAt);
        $this->assertEquals($this->time(), $scheduler?->lastBeatAt);
        $this->assertEquals($this->time('-5 seconds'), $this->heartbeats()->find(HeartbeatComponent::Queue)?->lastBeatAt);
        $this->assertNull($this->heartbeats()->find(HeartbeatComponent::Collector));
    }

    public function test_an_older_beat_does_not_replace_a_newer_one()
    {
        $this->heartbeats()->record(HeartbeatComponent::Queue, $this->time());
        $this->heartbeats()->record(HeartbeatComponent::Queue, $this->time('-1 microsecond'));

        $this->assertEquals($this->time(), $this->heartbeats()->find(HeartbeatComponent::Queue)?->lastBeatAt);
    }

    public function test_a_time_from_a_wrong_clock_does_not_block_later_updates()
    {
        $this->heartbeats()->record(HeartbeatComponent::Queue, $this->time('+1 hour'));
        $this->states()->saveRun(self::RUN, [$this->healthy('redis', '+1 hour')], $this->time('+1 hour'));

        $this->heartbeats()->record(HeartbeatComponent::Queue, $this->time());
        $this->states()->saveRun(self::LATER_RUN, [$this->healthy('redis')], $this->time());

        $this->assertEquals($this->time(), $this->heartbeats()->find(HeartbeatComponent::Queue)?->lastBeatAt);
        $this->assertEquals($this->time(), $this->heartbeats()->find(HeartbeatComponent::Collector)?->lastBeatAt);
        $this->assertSame(self::LATER_RUN, $this->states()->all()['redis']->runId);
    }

    public function test_a_run_stores_its_results_and_the_heartbeat_of_the_collector()
    {
        $result = ResultSerializerTest::everyKindOfValue();

        $this->states()->saveRun(self::RUN, [
            new TargetObservation('redis', CheckExecution::completed($this->time(), $result), MonitoringStatus::Critical),
            $this->failed('database'),
            $this->healthy('app'),
        ], $this->time('+2 seconds'));

        $states = $this->states()->all();

        $this->assertSame(['app', 'database', 'redis'], array_keys($states));

        $this->assertSame(self::RUN, $states['redis']->runId);
        $this->assertSame(ExecutionState::Completed, $states['redis']->execution->state);
        $this->assertEquals($this->time(), $states['redis']->execution->attemptedAt);
        $this->assertEquals($result, $states['redis']->execution->result);
        $this->assertSame(MonitoringStatus::Critical, $states['redis']->lastKnownStatus);
        $this->assertNull($states['redis']->lastHealthyAt);

        $this->assertSame(ExecutionState::Failed, $states['database']->execution->state);
        $this->assertSame(CheckFailureReason::Timeout, $states['database']->execution->failureReason);
        $this->assertNull($states['database']->execution->result);
        $this->assertNull($states['database']->lastKnownStatus);

        $this->assertSame(MonitoringStatus::Healthy, $states['app']->lastKnownStatus);
        $this->assertEquals($this->time(), $states['app']->lastHealthyAt);

        $this->assertEquals(
            $this->time('+2 seconds'),
            $this->heartbeats()->find(HeartbeatComponent::Collector)?->lastBeatAt,
        );
    }

    public function test_an_unknown_status_keeps_what_was_known_before()
    {
        $this->states()->saveRun(self::RUN, [$this->healthy('redis', '-60 seconds')], $this->time('-60 seconds'));
        $this->states()->saveRun(self::LATER_RUN, [$this->failed('redis')], $this->time());

        $state = $this->states()->all()['redis'];

        $this->assertSame(self::LATER_RUN, $state->runId);
        $this->assertSame(ExecutionState::Failed, $state->execution->state);
        $this->assertSame(MonitoringStatus::Healthy, $state->lastKnownStatus);
        $this->assertEquals($this->time('-60 seconds'), $state->lastHealthyAt);

        $critical = new TargetObservation(
            'redis',
            CheckExecution::completed($this->time('+1 second'), new CheckResult([])),
            MonitoringStatus::Critical,
        );
        $this->states()->saveRun(self::RUN, [$critical], $this->time('+1 second'));

        $state = $this->states()->all()['redis'];

        $this->assertNull($state->execution->failureReason);
        $this->assertSame(MonitoringStatus::Critical, $state->lastKnownStatus);
        $this->assertEquals($this->time('-60 seconds'), $state->lastHealthyAt);
    }

    public function test_an_older_result_does_not_replace_a_newer_one()
    {
        $this->states()->saveRun(self::LATER_RUN, [$this->failed('redis')], $this->time());
        $this->states()->saveRun(self::RUN, [
            $this->healthy('redis', '-1 microsecond'),
            $this->healthy('app', '-1 microsecond'),
        ], $this->time('-1 microsecond'));

        $states = $this->states()->all();

        $this->assertSame(self::LATER_RUN, $states['redis']->runId);
        $this->assertNull($states['redis']->lastKnownStatus);
        $this->assertSame(self::RUN, $states['app']->runId);
        $this->assertEquals($this->time(), $this->heartbeats()->find(HeartbeatComponent::Collector)?->lastBeatAt);
    }

    public function test_a_run_without_targets_still_completes()
    {
        $this->states()->saveRun(self::RUN, [], $this->time());

        $this->assertNotNull($this->heartbeats()->find(HeartbeatComponent::Collector));
    }

    public function test_a_target_observed_twice_is_rejected_before_anything_is_stored()
    {
        $this->assertRejected([$this->healthy('redis'), $this->failed('redis')]);
    }

    public function test_a_result_that_cannot_be_written_is_rejected_before_anything_is_stored()
    {
        $this->assertRejected([$this->healthy('app'), new TargetObservation(
            'redis',
            CheckExecution::completed($this->time(), new CheckResult([], [Metric::text('version', "7\0")])),
            MonitoringStatus::Unknown,
        )]);
    }

    public function test_one_result_that_cannot_be_read_does_not_hide_the_others()
    {
        $this->states()->saveRun(self::RUN, [$this->healthy('app'), $this->healthy('redis')], $this->time());

        DB::table('monitoring_target_states')->where('target_id', 'redis')->update([
            'result' => '{"written":"by another version"}',
            'last_known_status' => 'splendid',
        ]);

        $states = $this->states()->all();

        $this->assertSame(ExecutionState::Completed, $states['app']->execution->state);
        $this->assertSame(CheckFailureReason::InternalError, $states['redis']->execution->failureReason);
        $this->assertNull($states['redis']->lastKnownStatus);
    }

    /**
     * @param  list<TargetObservation>  $observations
     */
    private function assertRejected(array $observations): void
    {
        $rejected = false;

        try {
            $this->states()->saveRun(self::RUN, $observations, $this->time());
        } catch (InvalidArgumentException) {
            $rejected = true;
        }

        $this->assertTrue($rejected, 'The run was accepted.');
        $this->assertNothingIsStored();
    }

    private function assertNothingIsStored(): void
    {
        $this->assertSame([], $this->states()->all());
        $this->assertNull($this->heartbeats()->find(HeartbeatComponent::Collector));
    }
}
