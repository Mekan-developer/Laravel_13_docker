<?php

namespace Tests\Feature\Monitoring;

use App\Monitoring\Checks\HttpCheck;
use App\Monitoring\Checks\PostgresCheck;
use App\Monitoring\Checks\QueueWorkerCheck;
use App\Monitoring\Checks\RedisCheck;
use App\Monitoring\Checks\SchedulerCheck;
use App\Monitoring\Domain\CheckExecution;
use App\Monitoring\Domain\CollectorHealth;
use App\Monitoring\Domain\CollectorState;
use App\Monitoring\Domain\MonitoringStatus;
use App\Monitoring\Domain\StatusResolver;
use App\Monitoring\Domain\Target;
use App\Monitoring\Services\TargetRegistry;
use DateTimeImmutable;
use Illuminate\Support\Facades\Lang;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class MonitoringConfigTest extends TestCase
{
    public function test_the_shipped_configuration_is_valid()
    {
        $registry = new TargetRegistry(config('monitoring'));

        $this->assertSame(
            ['database', 'redis', 'app', 'nginx', 'queue', 'scheduler', 'backup'],
            array_keys($registry->targets),
        );
        $this->assertSame(['services', 'resources'], array_keys($registry->groups));
    }

    public function test_every_label_is_translated()
    {
        $registry = new TargetRegistry(config('monitoring'));
        $labels = array_column($registry->groups, 'label');

        foreach ($registry->targets as $target) {
            array_push($labels, $target->name, $target->type, ...array_column($target->metrics, 'label'));
        }

        foreach ($labels as $label) {
            if (str_starts_with($label, 'monitoring.')) {
                $this->assertTrue(Lang::has($label), "The translation [{$label}] is missing.");
            }
        }
    }

    public function test_the_default_retention_periods()
    {
        $this->assertSame([
            'raw_checks_hours' => 48,
            'rollups_days' => 35,
            'events_days' => 90,
            'closed_incidents_days' => 180,
        ], config('monitoring.retention'));
    }

    public function test_the_collector_and_the_scheduler_count_as_stopped_after_three_minutes()
    {
        $this->assertSame(['interval' => 60, 'stale_after_intervals' => 3], config('monitoring.collector'));
        $this->assertSame(['stale_after' => 180], config('monitoring.scheduler'));
    }

    public function test_the_targets_that_have_a_check()
    {
        $this->assertSame([
            'database' => PostgresCheck::class,
            'redis' => RedisCheck::class,
            'app' => HttpCheck::class,
            'nginx' => HttpCheck::class,
            'queue' => QueueWorkerCheck::class,
            'scheduler' => SchedulerCheck::class,
            'backup' => null,
        ], array_map(fn (Target $target) => $target->check, (new TargetRegistry(config('monitoring')))->targets));
    }

    public function test_the_container_creates_every_check()
    {
        foreach ((new TargetRegistry(config('monitoring')))->targets as $target) {
            if ($target->check !== null) {
                $this->assertInstanceOf($target->check, $this->app->make($target->check));
            }
        }
    }

    public function test_a_target_is_not_healthy_before_its_first_check()
    {
        $now = new DateTimeImmutable('2026-01-15T12:00:00+00:00');
        $resolver = new StatusResolver(
            staleAfterIntervals: 3,
            collectorIntervalSeconds: 60,
            schedulerStaleAfterSeconds: 180,
        );

        foreach ((new TargetRegistry(config('monitoring')))->targets as $target) {
            foreach ([CollectorState::Never, CollectorState::Running] as $state) {
                $health = $resolver->resolveTarget(
                    $target,
                    CheckExecution::pending(),
                    null,
                    new CollectorHealth($state, null, null),
                    $now,
                );

                $this->assertNotSame(MonitoringStatus::Healthy, $health->status, $target->id);
            }
        }
    }

    /**
     * The collector allows five seconds for one check. Every step may use its
     * limit almost completely without exceeding it.
     */
    public function test_the_time_limits_of_a_check_add_up_to_five_seconds_at_most()
    {
        $targets = (new TargetRegistry(config('monitoring')))->targets;

        $database = $targets['database']->options;
        $this->assertLessThanOrEqual(5, $database['connect_timeout'] + 2 * $database['query_timeout']);

        // The password, PING and INFO are read one after another.
        $redis = $targets['redis']->options;
        $this->assertLessThanOrEqual(5, $redis['connect_timeout'] + 3 * $redis['read_timeout']);

        foreach (['app', 'nginx'] as $id) {
            $this->assertLessThanOrEqual(5, $targets[$id]->options['timeout']);
            $this->assertLessThanOrEqual($targets[$id]->options['timeout'], $targets[$id]->options['connect_timeout']);
        }
    }

    public function test_a_worker_counts_as_stopped_after_three_minutes()
    {
        $this->assertSame(['heartbeat_age' => ['critical' => 180]], config('monitoring.targets.queue.thresholds'));
    }

    #[DataProvider('requirements')]
    public function test_whether_a_backup_and_a_queue_worker_are_required(string $environment, ?string $value, bool $required)
    {
        $this->assertSame($required, $this->isRequired('backup', 'MONITORING_BACKUP_REQUIRED', $environment, $value));
        $this->assertSame($required, $this->isRequired('queue', 'MONITORING_QUEUE_REQUIRED', $environment, $value));
    }

    /**
     * @return array<string, array{string, string|null, bool}>
     */
    public static function requirements(): array
    {
        return [
            'production, missing' => ['production', null, true],
            'production, empty' => ['production', '', true],
            'production, null' => ['production', 'null', true],
            'production, true' => ['production', 'true', true],
            'production, false' => ['production', 'false', false],
            'local, missing' => ['local', null, false],
            'local, empty' => ['local', '', false],
            'local, null' => ['local', 'null', false],
            'local, true' => ['local', 'true', true],
            'local, false' => ['local', 'false', false],
            'testing, missing' => ['testing', null, false],
            'testing, true' => ['testing', 'true', true],
        ];
    }

    /**
     * Loads the configuration file again, with the given environment.
     */
    private function isRequired(string $target, string $name, string $environment, ?string $value): bool
    {
        [$server, $env, $process] = [$_SERVER, $_ENV, getenv($name)];

        unset($_SERVER[$name], $_ENV[$name]);
        putenv($name);

        $_SERVER['APP_ENV'] = $environment;

        if ($value !== null) {
            $_SERVER[$name] = $value;
        }

        try {
            $registry = new TargetRegistry(require config_path('monitoring.php'));
        } finally {
            [$_SERVER, $_ENV] = [$server, $env];

            if ($process !== false) {
                putenv("{$name}={$process}");
            }
        }

        return $registry->find($target)->required;
    }
}
