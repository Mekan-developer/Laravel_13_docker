<?php

declare(strict_types=1);

namespace App\Monitoring;

use App\Monitoring\Domain\HeartbeatStore;
use App\Monitoring\Domain\TargetStateStore;
use App\Monitoring\Services\ResultSerializer;
use App\Monitoring\Storage\DatabaseHeartbeatStore;
use App\Monitoring\Storage\DatabaseTargetStateStore;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;
use PDO;

class MonitoringServiceProvider extends ServiceProvider
{
    private const CONNECTION = 'monitoring';

    public function register(): void
    {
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
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/migrations');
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
