<?php

declare(strict_types=1);

namespace App\Monitoring;

use App\Monitoring\Console\CollectCommand;
use App\Monitoring\Console\RunCheckCommand;
use App\Monitoring\Console\StatusCommand;
use App\Monitoring\Domain\HeartbeatStore;
use App\Monitoring\Domain\StatusResolver;
use App\Monitoring\Domain\TargetStateStore;
use App\Monitoring\Queue\RecordQueueHeartbeat;
use App\Monitoring\Scheduling\RecordSchedulerHeartbeat;
use App\Monitoring\Scheduling\RunScheduleCommand;
use App\Monitoring\Services\CheckRunner;
use App\Monitoring\Services\Collector;
use App\Monitoring\Services\ProcessDeadline;
use App\Monitoring\Services\ResultSerializer;
use App\Monitoring\Services\TargetRegistry;
use App\Monitoring\Storage\DatabaseHeartbeatStore;
use App\Monitoring\Storage\DatabaseTargetStateStore;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Console\Scheduling\ScheduleInterruptCommand;
use Illuminate\Console\Scheduling\SchedulePauseCommand;
use Illuminate\Console\Scheduling\ScheduleResumeCommand;
use Illuminate\Console\Scheduling\ScheduleRunCommand;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Queue\Events\Looping;
use Illuminate\Support\ServiceProvider;
use PDO;

use function Illuminate\Support\php_binary;

class MonitoringServiceProvider extends ServiceProvider
{
    private const CONNECTION = 'monitoring';

    public function register(): void
    {
        if ($this->app->runningConsoleCommand(RunCheckCommand::NAME)) {
            RunCheckCommand::limitBoot();
        } elseif ($this->app->runningConsoleCommand(CollectCommand::NAME)) {
            ProcessDeadline::set(Collector::SECONDS);
        }

        $this->app->singleton(DatabaseHeartbeatStore::class, fn (Application $app) => new DatabaseHeartbeatStore(
            $app->make('db'),
            $this->storageConnection(),
        ));

        $this->app->singleton(DatabaseTargetStateStore::class, fn (Application $app) => new DatabaseTargetStateStore(
            $app->make('db'),
            $this->storageConnection(),
            $app->make(DatabaseHeartbeatStore::class),
            $app->make(ResultSerializer::class),
        ));

        $this->app->alias(DatabaseHeartbeatStore::class, HeartbeatStore::class);
        $this->app->alias(DatabaseTargetStateStore::class, TargetStateStore::class);

        $this->app->singleton(CheckRunner::class, fn (Application $app) => new CheckRunner(
            [php_binary(), $app->basePath('artisan')],
            $app->make(ResultSerializer::class),
        ));

        $this->app->singleton(TargetRegistry::class, fn (Application $app) => new TargetRegistry(
            $app->make('config')->get('monitoring'),
        ));

        $this->app->singleton(StatusResolver::class, function (Application $app) {
            $config = $app->make('config');

            return new StatusResolver(
                staleAfterIntervals: $config->get('monitoring.collector.stale_after_intervals'),
                collectorIntervalSeconds: $config->get('monitoring.collector.interval'),
                schedulerStaleAfterSeconds: $config->get('monitoring.scheduler.stale_after'),
            );
        });

        // Not in the default cache: the collector has to run without Redis.
        $this->app->when(Collector::class)
            ->needs(LockProvider::class)
            ->give(fn (Application $app) => $app->make('cache')->store('database')->getStore());

        // One per worker, because it remembers when it was last called.
        $this->app->singleton(RecordQueueHeartbeat::class);

        $this->registerSchedulerSignals();
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/migrations');
        $this->commands([CollectCommand::class, RunCheckCommand::class, StatusCommand::class]);
        $this->app->make(Dispatcher::class)->listen(Looping::class, RecordQueueHeartbeat::class);

        // Added before the tasks of the application, so that none of them can delay or prevent these.
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->call(RecordSchedulerHeartbeat::class)
                ->name('monitoring:scheduler-heartbeat')
                ->everyMinute()
                ->evenWhenPaused()
                ->evenInMaintenanceMode();

            // Not in the background: its process would remain as a zombie under "schedule:work".
            $schedule->command(CollectCommand::NAME)
                ->name(CollectCommand::NAME)
                ->everyMinute()
                ->evenWhenPaused()
                ->evenInMaintenanceMode();
        });
    }

    /**
     * The pause and the interrupt signal of the scheduler are kept in the store
     * of its task locks instead of the default cache. The commands stay the
     * ones of Laravel.
     */
    private function registerSchedulerSignals(): void
    {
        $signals = fn (Application $app): Cache => $app->make('cache')->store($app->make('config')->get('cache.schedule_store'));

        $this->app->when([SchedulePauseCommand::class, ScheduleResumeCommand::class, ScheduleInterruptCommand::class])
            ->needs(Cache::class)
            ->give($signals);

        $this->app->extend(
            ScheduleRunCommand::class,
            fn (ScheduleRunCommand $command, Application $app) => new RunScheduleCommand($signals($app)),
        );
    }

    /**
     * Monitoring writes to the default database through a connection of its
     * own. Its time limits keep a slow database from holding up a queue worker,
     * and an open transaction of the application cannot take the data with it.
     */
    private function storageConnection(): string
    {
        $config = $this->app->make('config');
        $default = $config->get('database.default');
        $settings = $config->get("database.connections.{$default}");

        if (($settings['driver'] ?? null) !== 'pgsql') {
            return $default;
        }

        // A connection of this name in config/database.php takes precedence.
        if ($config->get('database.connections.'.self::CONNECTION) === null) {
            $config->set('database.connections.'.self::CONNECTION, [
                ...$settings,
                'options' => [PDO::ATTR_TIMEOUT => 2] + ($settings['options'] ?? []),
                'server_options' => [
                    ...$settings['server_options'] ?? [],
                    'statement_timeout' => 3000,
                    'lock_timeout' => 1000,
                ],
            ]);
        }

        return self::CONNECTION;
    }
}
