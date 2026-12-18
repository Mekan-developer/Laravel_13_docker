<?php

namespace Tests\Feature\Monitoring;

use App\Monitoring\Domain\CheckExecution;
use App\Monitoring\Domain\CheckFailed;
use App\Monitoring\Domain\CheckFailureReason;
use App\Monitoring\Domain\CheckResult;
use App\Monitoring\Domain\CollectorHealth;
use App\Monitoring\Domain\CollectorState;
use App\Monitoring\Domain\HeartbeatComponent;
use App\Monitoring\Domain\MonitoringStatus;
use App\Monitoring\Domain\StatusResolver;
use App\Monitoring\Services\TargetRegistry;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The checks of the scheduler and of the queue worker, as they are configured.
 */
class HeartbeatChecksTest extends TestCase
{
    use RefreshDatabase, StorageFixtures;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo($this->time());
    }

    #[DataProvider('schedulers')]
    public function test_the_scheduler(MonitoringStatus $expected, ?int $beatSecondsAgo, bool $paused)
    {
        if ($beatSecondsAgo !== null) {
            $this->heartbeats()->record(HeartbeatComponent::Scheduler, $this->time("-{$beatSecondsAgo} seconds"));
        }

        if ($paused) {
            $this->artisan('schedule:pause')->assertSuccessful();
        }

        $this->assertTarget($expected, 'scheduler', $beatSecondsAgo);
    }

    /**
     * @return array<string, array{MonitoringStatus, int|null, bool}>
     */
    public static function schedulers(): array
    {
        return [
            'never reported' => [MonitoringStatus::Unknown, null, false],
            'alive' => [MonitoringStatus::Healthy, 0, false],
            'at the limit' => [MonitoringStatus::Healthy, 180, false],
            'stale' => [MonitoringStatus::Critical, 181, false],
            'paused' => [MonitoringStatus::Warning, 0, true],
            'paused and stale' => [MonitoringStatus::Critical, 181, true],
        ];
    }

    public function test_the_scheduler_is_healthy_again_when_the_schedule_continues()
    {
        $this->heartbeats()->record(HeartbeatComponent::Scheduler, $this->time());
        $this->artisan('schedule:pause')->assertSuccessful();
        $this->artisan('schedule:continue')->assertSuccessful();

        $this->assertTarget(MonitoringStatus::Healthy, 'scheduler', 0);
    }

    #[DataProvider('workers')]
    public function test_the_queue_worker(
        MonitoringStatus $expected,
        bool $required,
        bool $maintenance,
        ?int $beatSecondsAgo,
        ?int $schedulerStartedSecondsAgo,
    ) {
        config(['monitoring.targets.queue.required' => $required]);

        if ($schedulerStartedSecondsAgo !== null) {
            $this->heartbeats()->record(HeartbeatComponent::Scheduler, $this->time("-{$schedulerStartedSecondsAgo} seconds"));
            $this->heartbeats()->record(HeartbeatComponent::Scheduler, $this->time());
        }

        if ($beatSecondsAgo !== null) {
            $this->heartbeats()->record(HeartbeatComponent::Queue, $this->time("-{$beatSecondsAgo} seconds"));
        }

        if ($maintenance) {
            $this->app->maintenanceMode()->activate([]);
        }

        try {
            $this->assertTarget($expected, 'queue', $beatSecondsAgo);
        } finally {
            $this->app->maintenanceMode()->deactivate();
        }
    }

    /**
     * @return array<string, array{MonitoringStatus, bool, bool, int|null, int|null}>
     */
    public static function workers(): array
    {
        return [
            'alive' => [MonitoringStatus::Healthy, true, false, 0, 1000],
            'alive, optional' => [MonitoringStatus::Healthy, false, false, 0, 1000],
            'alive, maintenance' => [MonitoringStatus::Healthy, true, true, 0, 1000],
            'at the limit' => [MonitoringStatus::Healthy, true, false, 180, 1000],
            'stale' => [MonitoringStatus::Critical, true, false, 181, 1000],
            'stale, optional' => [MonitoringStatus::Critical, false, false, 181, 1000],
            'stale, maintenance' => [MonitoringStatus::Unknown, true, true, 181, 1000],
            'never, the scheduler neither' => [MonitoringStatus::Unknown, true, false, null, null],
            'never, the scheduler just started' => [MonitoringStatus::Unknown, true, false, null, 180],
            'never, the scheduler runs for long' => [MonitoringStatus::Critical, true, false, null, 181],
            'never, optional' => [MonitoringStatus::Unknown, false, false, null, 1000],
            'never, maintenance' => [MonitoringStatus::Unknown, true, true, null, 1000],
        ];
    }

    public function test_heartbeats_that_cannot_be_read_are_an_internal_error_without_details()
    {
        Schema::drop('monitoring_heartbeats');

        foreach (['scheduler', 'queue'] as $target) {
            try {
                $this->check($target);
            } catch (CheckFailed $e) {
                $this->assertSame(CheckFailureReason::InternalError, $e->reason);
                $this->assertSame(QueryException::class, $e->origin?->exception);
                $this->assertNull($e->getPrevious());

                continue;
            }

            $this->fail("The check of the {$target} did not fail.");
        }
    }

    public function test_the_queue_needs_a_limit()
    {
        config(['monitoring.targets.queue.thresholds' => []]);

        $this->expectExceptionObject(new CheckFailed(CheckFailureReason::InternalError));

        $this->check('queue');
    }

    private function assertTarget(MonitoringStatus $expected, string $id, ?int $beatSecondsAgo): void
    {
        $now = $this->time();
        $result = $this->check($id);
        $target = (new TargetRegistry(config('monitoring')))->find($id);

        $this->assertNotNull($target);
        $this->assertSame($expected, $this->app->make(StatusResolver::class)->resolveTarget(
            $target,
            CheckExecution::completed($now, $result),
            null,
            new CollectorHealth(CollectorState::Running, null, $now),
            $now,
        )->status);

        $this->assertSame(
            $beatSecondsAgo === null ? null : ['at' => $now->modify("-{$beatSecondsAgo} seconds")->format(DATE_ATOM), 'display' => 'since'],
            $result->metrics['last_heartbeat']->data,
        );
    }

    private function check(string $id): CheckResult
    {
        $target = (new TargetRegistry(config('monitoring')))->find($id);

        return $this->app->make((string) $target?->check)->run($target);
    }
}
