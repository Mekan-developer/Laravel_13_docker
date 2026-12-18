<?php

namespace Tests\Feature\Monitoring;

use App\Monitoring\Domain\CollectorStopCause;
use App\Monitoring\Domain\Heartbeat;
use App\Monitoring\Domain\HeartbeatComponent;
use App\Monitoring\Domain\StatusResolver;
use Illuminate\Bus\UniqueLock;
use Illuminate\Cache\ArrayStore;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Scheduling\CallbackEvent;
use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Console\Scheduling\ScheduleRunCommand;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Foundation\MaintenanceMode;
use Illuminate\Database\QueryException;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ProcessUtils;
use Illuminate\Support\Sleep;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Unit\Monitoring\ScriptedServer;
use Throwable;

/**
 * Runs Laravel's own commands, so that an upgrade which renames a signal or
 * moves it is noticed. The default cache is a Redis that is not running.
 */
trait SchedulerTests
{
    use StorageFixtures;

    /**
     * What the tasks did. They must not assert anything themselves, because the
     * scheduler catches every error of a task.
     *
     * @var list<int|string>
     */
    private array $ran = [];

    /** The real one is left out by default. It has tests of its own. */
    private bool $usesFakeCollector = false;

    private function useStoppedRedis(): void
    {
        config([
            'cache.default' => 'redis',
            'database.redis.options.prefix' => '',
            'database.redis.cache' => ['host' => '127.0.0.1', 'port' => ScriptedServer::closedPort(), 'max_retries' => 0],
        ]);
        config(['database.redis.default' => config('database.redis.cache')]);
    }

    public function test_the_default_cache_of_these_tests_does_not_work()
    {
        $this->assertSame('redis', Cache::getDefaultDriver());

        $this->expectException(Throwable::class);

        Cache::get('anything');
    }

    #[DataProvider('resumeCommands')]
    public function test_a_pause_stops_ordinary_tasks_but_not_the_heartbeat(string $resume)
    {
        $this->addTask('ordinary');

        $this->artisan('schedule:pause')->assertSuccessful();
        $this->runSchedule();

        $this->assertSame([], $this->ran);
        $this->assertEquals($this->time(), $this->heartbeat()?->lastBeatAt);

        $this->travelTo($this->time('+1 minute'));
        $this->artisan($resume)->assertSuccessful();
        $this->runSchedule();

        $this->assertSame(['ordinary'], $this->ran);
        $this->assertEquals($this->time(), $this->heartbeat()?->firstBeatAt);
        $this->assertEquals($this->time('+1 minute'), $this->heartbeat()?->lastBeatAt);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function resumeCommands(): array
    {
        return ['continue' => ['schedule:continue'], 'resume' => ['schedule:resume']];
    }

    public function test_an_interrupt_ends_the_current_run_but_not_the_next_one()
    {
        Sleep::fake(syncWithCarbon: true);

        $this->schedule()->call(function () {
            $this->ran[] = 'repeated';

            if (count($this->ran) === 3) {
                Artisan::call('schedule:interrupt');
            }
        })->everySecond();

        $this->runSchedule();
        $this->assertCount(3, $this->ran);

        $this->travelTo($this->time('+1 minute'));
        $this->runSchedule();
        $this->assertGreaterThan(3 + 50, count($this->ran));
    }

    public function test_a_pause_during_a_run_stops_its_repeated_tasks()
    {
        Sleep::fake(syncWithCarbon: true);

        $this->schedule()->call(function () {
            $this->ran[] = 'repeated';
            Artisan::call('schedule:pause');
        })->everySecond();

        $this->runSchedule();

        $this->assertSame(['repeated'], $this->ran);
    }

    public function test_the_signals_are_not_kept_in_the_default_cache()
    {
        config(['cache.default' => 'array']);

        $this->artisan('schedule:pause')->assertSuccessful();
        $this->artisan('schedule:interrupt')->assertSuccessful();

        foreach (['illuminate:schedule:paused', 'illuminate:schedule:interrupt'] as $signal) {
            $this->assertFalse(Cache::has($signal));
            $this->assertTrue(Cache::store('database')->has($signal));
        }

        // Clearing the cache of the application does not resume the schedule.
        $this->artisan('cache:clear')->assertSuccessful();
        $this->assertTrue(Cache::store('database')->has('illuminate:schedule:paused'));
    }

    public function test_scheduled_tasks_still_get_the_default_cache()
    {
        config(['cache.default' => 'array']);
        $stores = [];

        $this->schedule()->call(function (Repository $injected) use (&$stores) {
            $stores = [$injected->getStore(), app(Repository::class)->getStore(), cache()->getStore()];
        })->everyMinute();

        $this->runSchedule();

        $this->assertCount(3, $stores);
        $this->assertContainsOnlyInstancesOf(ArrayStore::class, $stores);
        $this->assertInstanceOf(ArrayStore::class, app(Repository::class)->getStore());
    }

    /**
     * The scheduler takes this lock and the queue releases it. A lock that is
     * taken in one store and released in another would block the job for good.
     */
    public function test_the_lock_of_a_unique_job_is_taken_and_released_in_the_default_cache()
    {
        config(['cache.default' => 'array']);
        $isFree = fn (): bool => (new UniqueLock(Cache::store('array')))->acquire(new UniqueScheduledJob);

        UniqueScheduledJob::$whileRunning = function () use ($isFree) {
            $this->ran[] = $isFree() ? 'free' : 'locked';
            $this->ran[] = DB::table('cache_locks')->count();
        };
        $this->schedule()->job(new UniqueScheduledJob)->everyMinute();

        $this->runSchedule();

        $this->assertSame(['locked', 0], $this->ran);
        $this->assertTrue($isFree());
    }

    public function test_the_lock_of_a_task_is_taken_and_released_in_the_database()
    {
        $task = $this->addTask('exclusive', fn () => $this->ran[] = DB::table('cache_locks')->count())
            ->withoutOverlapping();

        $this->runSchedule();

        $this->assertSame(['exclusive', 1], $this->ran);
        $this->assertNoTaskLocks();

        // Another run holds the lock.
        $this->assertTrue($task->mutex->create($task));
        $this->runSchedule();

        $this->assertSame(['exclusive', 1], $this->ran);
        $this->assertSame(1, DB::table('cache_locks')->count());
    }

    /**
     * A task in the background is finished by another process, which only
     * knows the name of the lock.
     */
    public function test_the_lock_of_a_background_task_is_released_by_the_command_that_finishes_it()
    {
        $task = $this->schedule()->command('inspire')->everyMinute()->withoutOverlapping()->runInBackground();

        $this->assertTrue($task->mutex->create($task));
        $this->assertSame(1, DB::table('cache_locks')->count());

        $this->artisan('schedule:finish', ['id' => $task->mutexName()])->assertSuccessful();

        $this->assertNoTaskLocks();
    }

    public function test_a_task_for_one_server_uses_the_database_too()
    {
        $this->addTask('once')->onOneServer();

        $this->runSchedule();

        $this->assertSame(['once'], $this->ran);
        $this->assertSame(1, DB::table('cache_locks')->count());
    }

    public function test_ordinary_tasks_do_not_run_in_maintenance_mode()
    {
        $this->addTask('ordinary');
        $this->useMaintenanceMode();

        $this->runSchedule();

        $this->assertSame([], $this->ran);
        $this->assertEquals($this->time(), $this->heartbeat()?->lastBeatAt);
    }

    private function useMaintenanceMode(): void
    {
        $this->app->instance(MaintenanceMode::class, new class implements MaintenanceMode
        {
            public function activate(array $payload): void {}

            public function deactivate(): void {}

            public function active(): bool
            {
                return true;
            }

            public function data(): array
            {
                return [];
            }
        });
    }

    public function test_the_heartbeat_comes_first_and_the_collector_second()
    {
        $this->addTask('ordinary');

        $this->assertSame(
            ['monitoring:scheduler-heartbeat', 'monitoring:collect', 'ordinary'],
            array_map(fn (ScheduledEvent $event) => $event->description, $this->schedule()->events()),
        );
    }

    public function test_the_collector_runs_while_the_schedule_is_paused_and_in_maintenance_mode()
    {
        $this->assertStringEndsWith('monitoring:collect', (string) $this->collector()->command);

        $this->useFakeCollector();
        $this->addTask('ordinary');
        $this->artisan('schedule:pause')->assertSuccessful();
        $this->runSchedule();

        $this->artisan('schedule:continue')->assertSuccessful();
        $this->useMaintenanceMode();
        $this->runSchedule();

        $this->assertSame(['collector', 'collector'], $this->ran);
    }

    /**
     * Laravel decides which tasks are due before it runs the first one.
     */
    public function test_a_long_collector_delays_other_tasks_but_does_not_skip_them()
    {
        $this->useFakeCollector(function () {
            $this->ran[] = $this->heartbeat()?->lastBeatAt == $this->time() ? 'after the heartbeat' : 'too early';
            $this->travelTo($this->time('+70 seconds'));
        });
        $this->addTask('every minute');
        $this->addTask('only now')->cron('0 12 * * *');
        $this->addTask('exclusive')->withoutOverlapping();
        $this->addTask('one server')->onOneServer();

        $this->runSchedule();

        $this->assertSame(
            ['collector', 'after the heartbeat', 'every minute', 'only now', 'exclusive', 'one server'],
            $this->ran,
        );
    }

    /**
     * The only tasks that lose runs: Laravel repeats them once all others are done.
     */
    public function test_a_long_collector_shortens_the_time_for_repeated_tasks()
    {
        Sleep::fake(syncWithCarbon: true);
        $this->useFakeCollector(fn () => $this->travelTo($this->time('+40 seconds')));
        $this->addTask('repeated')->everyTenSeconds();

        $this->runSchedule();

        // At 40 and 50 seconds, instead of six times.
        $this->assertSame(['collector', 'repeated', 'repeated'], $this->ran);
    }

    public function test_a_collector_that_fails_does_not_affect_other_tasks()
    {
        $this->useFakeCollector(code: 'exit(1);');
        $this->addTask('ordinary');

        $this->runSchedule();

        $this->assertSame(['collector', 'ordinary'], $this->ran);
        $this->assertEquals($this->time(), $this->heartbeat()?->lastBeatAt);
    }

    public function test_a_task_that_fails_does_not_affect_the_heartbeat()
    {
        $this->addTask('failing', fn () => abort(500));

        $this->runSchedule();

        $this->assertSame(['failing'], $this->ran);
        $this->assertEquals($this->time(), $this->heartbeat()?->lastBeatAt);
    }

    public function test_a_heartbeat_that_cannot_be_stored_is_a_failed_task_and_gets_stale()
    {
        $this->addTask('ordinary');
        $this->runSchedule();

        $this->travelTo($this->time('+181 seconds'));
        $log = $this->withoutTable('monitoring_heartbeats', fn () => $this->runScheduleWithFailingHeartbeat());

        $this->assertSame(['ordinary', 'ordinary'], $this->ran);
        $this->assertSame(QueryException::class, $log->context['exception']);
        $this->assertEquals($this->time(), $this->heartbeat()?->lastBeatAt);

        $collector = (new StatusResolver(3, 60, config('monitoring.scheduler.stale_after')))
            ->resolveCollector($this->time('+180 seconds'), $this->heartbeat(), $this->time('+181 seconds'));

        $this->assertSame(CollectorStopCause::SchedulerStopped, $collector->cause);
    }

    /**
     * Whether the schedule is paused is not known then. Laravel runs nothing,
     * and neither may there be a sign of life.
     */
    public function test_nothing_runs_and_no_heartbeat_is_stored_without_the_signals()
    {
        $this->addTask('ordinary');
        $failed = false;

        try {
            $this->withoutTable('cache', fn () => $this->runSchedule());
        } catch (QueryException) {
            $failed = true;
        }

        $this->assertTrue($failed);
        $this->assertSame([], $this->ran);
        $this->assertNull($this->heartbeat());
    }

    /**
     * @return MessageLogged The only message. It holds nothing but the origin of the error.
     */
    private function runScheduleWithFailingHeartbeat(): MessageLogged
    {
        $messages = [];
        $failed = [];
        Event::listen(function (MessageLogged $message) use (&$messages) {
            $messages[] = $message;
        });
        Event::listen(function (ScheduledTaskFailed $event) use (&$failed) {
            $failed[] = $event->task->description;
        });

        $this->runSchedule();

        $this->assertSame(['monitoring:scheduler-heartbeat'], $failed);
        $this->assertCount(1, $messages);
        $this->assertSame('error', $messages[0]->level);
        $this->assertSame('The scheduler heartbeat could not be stored.', $messages[0]->message);
        $this->assertSame(['exception', 'file', 'line'], array_keys($messages[0]->context));

        return $messages[0];
    }

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    private function withoutTable(string $table, callable $callback): mixed
    {
        Schema::rename($table, "{$table}_moved");

        try {
            return $callback();
        } finally {
            Schema::rename("{$table}_moved", $table);
        }
    }

    /**
     * Every minute the scheduler starts a new process, so the command must not be reused.
     */
    private function runSchedule(): void
    {
        if (! $this->usesFakeCollector) {
            $this->collector()->skip(true);
        }

        $this->app->forgetInstance(ScheduleRunCommand::class);
        $this->app->make(Kernel::class)->setArtisan(null);

        $this->artisan('schedule:run')->assertSuccessful()->run();
    }

    private function collector(): ScheduledEvent
    {
        $events = array_filter(
            $this->schedule()->events(),
            fn (ScheduledEvent $event) => $event->description === 'monitoring:collect',
        );
        $this->assertCount(1, $events);

        return array_values($events)[0];
    }

    /**
     * Another process takes the place of the collector, which would need the
     * targets. The callback runs before it.
     */
    private function useFakeCollector(?callable $callback = null, string $code = ''): void
    {
        $this->usesFakeCollector = true;
        $event = $this->collector();
        $event->command = ProcessUtils::escapeArgument(PHP_BINARY).' -r '.ProcessUtils::escapeArgument($code);
        $event->before(function () use ($callback) {
            $this->ran[] = 'collector';

            if ($callback !== null) {
                $callback();
            }
        });
    }

    private function addTask(string $name, ?callable $callback = null): CallbackEvent
    {
        return $this->schedule()->call(function () use ($name, $callback) {
            $this->ran[] = $name;

            if ($callback !== null) {
                $callback();
            }
        })->name($name)->everyMinute();
    }

    private function schedule(): Schedule
    {
        return $this->app->make(Schedule::class);
    }

    private function heartbeat(): ?Heartbeat
    {
        return $this->heartbeats()->find(HeartbeatComponent::Scheduler);
    }

    private function assertNoTaskLocks(): void
    {
        $this->assertSame(0, DB::table('cache_locks')->count());
    }
}
