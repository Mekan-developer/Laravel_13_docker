<?php

declare(strict_types=1);

namespace App\Monitoring;

use App\Monitoring\Console\RunCheckCommand;
use App\Monitoring\Domain\HeartbeatStore;
use App\Monitoring\Domain\TargetStateStore;
use App\Monitoring\Scheduling\RecordSchedulerHeartbeat;
use App\Monitoring\Scheduling\RunScheduleCommand;
use App\Monitoring\Services\CheckRunner;
use App\Monitoring\Services\ResultSerializer;
use App\Monitoring\Storage\DatabaseHeartbeatStore;
use App\Monitoring\Storage\DatabaseTargetStateStore;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Console\Scheduling\ScheduleInterruptCommand;
use Illuminate\Console\Scheduling\SchedulePauseCommand;
use Illuminate\Console\Scheduling\ScheduleResumeCommand;
use Illuminate\Console\Scheduling\ScheduleRunCommand;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Contracts\Foundation\Application;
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

        $this->registerSchedulerSignals();
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/migrations');
        $this->commands([RunCheckCommand::class]);

        // Added before the tasks of the application, so that none of them can delay or prevent it.
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->call(RecordSchedulerHeartbeat::class)
                ->name('monitoring:scheduler-heartbeat')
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
