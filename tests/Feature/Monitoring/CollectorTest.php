<?php

namespace Tests\Feature\Monitoring;

use App\Monitoring\Domain\CheckFailureReason;
use App\Monitoring\Domain\CollectorState;
use App\Monitoring\Domain\CollectorStopCause;
use App\Monitoring\Domain\ExecutionState;
use App\Monitoring\Domain\HeartbeatComponent;
use App\Monitoring\Domain\MonitoringStatus;
use App\Monitoring\Domain\StatusResolver;
use App\Monitoring\Services\CheckRunner;
use App\Monitoring\Services\Collector;
use App\Monitoring\Services\ResultSerializer;
use DateTimeImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use ReflectionClassConstant;
use Tests\TestCase;
use Tests\Unit\Monitoring\FakeCheck;

/**
 * The processes are those of fake-check.php.
 */
class CollectorTest extends TestCase
{
    use RefreshDatabase, RunsProcesses, StorageFixtures;

    /** @var list<MessageLogged> */
    private array $logged = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->createDirectory();
        $this->travelTo($this->time());
        $this->app->instance(CheckRunner::class, new CheckRunner(
            [PHP_BINARY, __DIR__.'/fake-check.php', $this->directory],
            new ResultSerializer,
            20,
            1,
        ));
        Event::listen(function (MessageLogged $message) {
            $this->logged[] = $message;
        });
    }

    protected function tearDown(): void
    {
        $this->deleteDirectory();

        parent::tearDown();
    }

    public function test_a_run_stores_every_result_and_its_heartbeat()
    {
        $this->useTargets(['healthy', 'hanging', 'failed', 'crashing', 'optional' => ['check' => null]]);

        $this->artisan('monitoring:collect')->assertSuccessful();

        $states = $this->states()->all();
        $this->assertSame(['crashing', 'failed', 'hanging', 'healthy'], array_keys($states));

        $this->assertSame(ExecutionState::Completed, $states['healthy']->execution->state);
        $this->assertSame(MonitoringStatus::Healthy, $states['healthy']->lastKnownStatus);
        $this->assertEquals($this->time(), $states['healthy']->lastHealthyAt);

        foreach ([
            'hanging' => CheckFailureReason::Timeout,
            'failed' => CheckFailureReason::InvalidData,
            'crashing' => CheckFailureReason::InternalError,
        ] as $id => $reason) {
            $this->assertSame($reason, $states[$id]->execution->failureReason);
            $this->assertNull($states[$id]->lastKnownStatus);
        }

        $runs = array_unique(array_column($states, 'runId'));
        $this->assertCount(1, $runs);
        $this->assertTrue(Str::isUuid(reset($runs)));
        $this->assertEquals($this->time(), $this->collectorBeat());
    }

    public function test_only_internal_errors_are_logged_and_without_details()
    {
        // "invalid-json" writes a secret instead of its result.
        $this->useTargets(['healthy', 'hanging', 'failed', 'crashing', 'invalid-json']);

        $this->artisan('monitoring:collect')->assertSuccessful();

        $run = $this->states()->all()['healthy']->runId;
        $this->assertCount(2, $this->logged);
        $this->assertSame(['error', 'error'], array_column($this->logged, 'level'));

        $this->assertSame(
            ['target' => 'crashing', 'check' => FakeCheck::class, 'run' => $run],
            $this->logged[0]->context,
        );
        $this->assertSame(
            ['target', 'check', 'run', 'exception', 'file', 'line'],
            array_keys($this->logged[1]->context),
        );
        $this->assertSame('app/Monitoring/Services/CheckMessage.php', $this->logged[1]->context['file']);
        $this->assertStringNotContainsString('secret', (string) json_encode($this->logged));
    }

    public function test_a_target_is_checked_when_its_interval_has_passed()
    {
        $this->useTargets(['healthy-1', 'healthy-2' => ['interval' => 300]]);
        $checkedAt = ['healthy-1' => [], 'healthy-2' => []];

        // A run may start a few seconds early or late.
        foreach ([0, 62, 119, 181, 240, 299, 360] as $seconds) {
            $this->travelTo($this->time("+{$seconds} seconds"));
            $this->artisan('monitoring:collect')->assertSuccessful();

            foreach ($this->states()->all() as $id => $state) {
                if ($state->execution->attemptedAt == $this->time("+{$seconds} seconds")) {
                    $checkedAt[$id][] = $seconds;
                }
            }

            $this->assertEquals($this->time("+{$seconds} seconds"), $this->collectorBeat());
        }

        $this->assertSame([0, 62, 119, 181, 240, 299, 360], $checkedAt['healthy-1']);
        $this->assertSame([0, 299], $checkedAt['healthy-2']);
    }

    public function test_a_second_run_does_nothing_while_the_first_one_is_in_progress()
    {
        $this->useTargets(['healthy']);
        $this->assertTrue(Cache::store('database')->lock('monitoring:collector', 50)->get());

        $this->artisan('monitoring:collect')->assertSuccessful();

        $this->assertFileDoesNotExist("{$this->directory}/healthy.pid");
        $this->assertSame([], $this->states()->all());
        $this->assertNull($this->collectorBeat());
        $this->assertSame([], $this->logged);

        // The first run was killed and could not release its lock. The next minute works again.
        $this->travelTo($this->time('+60 seconds'));
        $this->artisan('monitoring:collect')->assertSuccessful();

        $this->assertEquals($this->time('+60 seconds'), $this->collectorBeat());
        $this->assertSame(0, DB::table('cache_locks')->count());
    }

    public function test_a_run_that_cannot_store_its_results_fails_and_the_next_one_recovers()
    {
        $this->useTargets(['healthy']);
        $this->heartbeats()->record(HeartbeatComponent::Scheduler, $this->time());
        $this->artisan('monitoring:collect')->assertSuccessful();

        Schema::rename('monitoring_heartbeats', 'moved');
        $this->travelTo($this->time('+60 seconds'));
        $this->artisan('monitoring:collect')->assertFailed();
        Schema::rename('moved', 'monitoring_heartbeats');

        // Neither the result nor the heartbeat was stored, and the lock is free.
        $this->assertEquals($this->time(), $this->states()->all()['healthy']->execution->attemptedAt);
        $this->assertEquals($this->time(), $this->collectorBeat());
        $this->assertSame(0, DB::table('cache_locks')->count());

        $this->assertCount(1, $this->logged);
        $this->assertSame('The monitoring collector failed.', $this->logged[0]->message);
        $this->assertSame(['exception', 'file', 'line'], array_keys($this->logged[0]->context));
        $this->assertSame(QueryException::class, $this->logged[0]->context['exception']);

        $this->travelTo($this->time('+181 seconds'));
        $this->heartbeats()->record(HeartbeatComponent::Scheduler, $this->time('+181 seconds'));
        $this->assertSame([CollectorState::Stopped, CollectorStopCause::CollectorFailing], $this->collectorHealth());

        $this->artisan('monitoring:collect')->assertSuccessful();
        $this->assertSame([CollectorState::Running, null], $this->collectorHealth());
    }

    public function test_an_invalid_configuration_fails_the_run_without_a_heartbeat()
    {
        config(['monitoring.targets' => ['healthy' => ['name' => 'secret']]]);

        $this->artisan('monitoring:collect')->assertFailed();

        $this->assertNull($this->collectorBeat());
        $this->assertCount(1, $this->logged);
        $this->assertStringNotContainsString('secret', (string) json_encode($this->logged));
    }

    public function test_a_run_ends_before_its_lock_and_the_lock_before_the_next_run()
    {
        $constant = fn (string $name) => (new ReflectionClassConstant(Collector::class, $name))->getValue();

        $this->assertSame([30, 40, 50], [$constant('CHECK_SECONDS'), Collector::SECONDS, $constant('LOCK_SECONDS')]);
    }

    /**
     * @param  array<int|string, string|array<string, mixed>>  $targets
     */
    private function useTargets(array $targets): void
    {
        $configured = [];

        foreach ($targets as $id => $settings) {
            [$id, $settings] = is_array($settings) ? [$id, $settings] : [$settings, []];
            $configured[$id] = [
                'name' => $id,
                'type' => 'type',
                'group' => 'services',
                'check' => FakeCheck::class,
                'required_conditions' => ['unreachable'],
                ...$settings,
            ];
        }

        config(['monitoring.targets' => $configured]);
    }

    private function collectorBeat(): ?DateTimeImmutable
    {
        return $this->heartbeats()->find(HeartbeatComponent::Collector)?->lastBeatAt;
    }

    /**
     * @return array{CollectorState, CollectorStopCause|null}
     */
    private function collectorHealth(): array
    {
        $health = $this->app->make(StatusResolver::class)->resolveCollector(
            $this->collectorBeat(),
            $this->heartbeats()->find(HeartbeatComponent::Scheduler),
            now()->toDateTimeImmutable(),
        );

        return [$health->state, $health->cause];
    }
}
