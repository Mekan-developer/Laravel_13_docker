<?php

use App\Monitoring\Checks\HttpCheck;
use App\Monitoring\Checks\PostgresCheck;
use App\Monitoring\Checks\QueueWorkerCheck;
use App\Monitoring\Checks\RedisCheck;
use App\Monitoring\Checks\SchedulerCheck;

/*
 | Whether a target is required. Without a setting it is in production only. An
 | empty value counts as not set, so it cannot hide that something is missing.
 */
$required = fn (mixed $setting): bool => in_array($setting, [null, ''], true)
    ? env('APP_ENV', 'production') === 'production'
    : (bool) $setting;

return [

    /*
    |--------------------------------------------------------------------------
    | Collector
    |--------------------------------------------------------------------------
    |
    | How often, in seconds, results are expected to be collected. Data older
    | than "stale_after_intervals" intervals is no longer trusted: its target
    | becomes "unknown" and the last known status is shown next to it.
    |
    */

    'collector' => [
        'interval' => 60,
        'stale_after_intervals' => 3,
    ],

    /*
    |--------------------------------------------------------------------------
    | Scheduler
    |--------------------------------------------------------------------------
    |
    | The scheduler reports every minute that it is alive. Once its last report
    | is older than "stale_after" seconds it counts as stopped, whatever the
    | interval of the collector is.
    |
    */

    'scheduler' => [
        'stale_after' => 180,
    ],

    /*
    |--------------------------------------------------------------------------
    | Retention
    |--------------------------------------------------------------------------
    |
    | How long monitoring history is kept. Open incidents are never removed,
    | closed ones are kept for the given number of days after they closed.
    |
    */

    'retention' => [
        'raw_checks_hours' => 48,
        'rollups_days' => 35,
        'events_days' => 90,
        'closed_incidents_days' => 180,
    ],

    /*
    |--------------------------------------------------------------------------
    | Groups
    |--------------------------------------------------------------------------
    |
    | Sections of the dashboard, in display order. Labels here and below may
    | be plain text or translation keys.
    |
    | Supported displays: "cards", "rows"
    |
    */

    'groups' => [
        'services' => [
            'label' => 'monitoring.groups.services',
            'display' => 'cards',
        ],
        'resources' => [
            'label' => 'monitoring.groups.resources',
            'display' => 'rows',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Target Defaults
    |--------------------------------------------------------------------------
    |
    | Used by every target that does not set its own value.
    |
    */

    'defaults' => [
        'icon' => 'server',
        'interval' => 60,
        'required' => true,
    ],

    /*
    |--------------------------------------------------------------------------
    | Targets
    |--------------------------------------------------------------------------
    |
    | Everything that is monitored, keyed by a stable identifier. History is
    | stored under this identifier, so renaming it starts a new history.
    |
    | check                Class implementing App\Monitoring\Domain\Check, or
    |                      null when the target is not configured.
    | required             A required target that is not configured is shown
    |                      as a warning, an optional one is listed separately.
    | required_conditions  Conditions the check must evaluate before the
    |                      target can be healthy. Needed once "check" is set.
    | thresholds           Limits per value: ['warning' => 1, 'critical' => 2].
    | metrics              Metrics to show, in display order. Types: "number",
    |                      "percent", "duration", "bytes", "usage",
    |                      "timestamp", "text".
    | options              Settings of the check, such as addresses. They are
    |                      never sent to the browser. Each check documents its
    |                      own. Time limits are in seconds, and one check should
    |                      not take longer than five seconds altogether.
    |
    */

    'targets' => [

        'database' => [
            'name' => 'PostgreSQL',
            'type' => 'monitoring.types.database',
            'icon' => 'database',
            'group' => 'services',
            'check' => PostgresCheck::class,
            'required_conditions' => ['unreachable'],
            'options' => ['connection' => 'pgsql', 'connect_timeout' => 2, 'query_timeout' => 1],
            'primary_metric' => 'response_time',
            'metrics' => [
                'response_time' => ['label' => 'monitoring.metrics.response_time', 'type' => 'duration'],
                'connections' => ['label' => 'monitoring.metrics.connections', 'type' => 'usage'],
                'database_size' => ['label' => 'monitoring.metrics.database_size', 'type' => 'bytes'],
            ],
        ],

        'redis' => [
            'name' => 'Redis',
            'type' => 'monitoring.types.cache',
            'icon' => 'zap',
            'group' => 'services',
            'check' => RedisCheck::class,
            'required_conditions' => ['unreachable'],
            'options' => ['connection' => 'default', 'connect_timeout' => 1, 'read_timeout' => 1],
            'primary_metric' => 'response_time',
            'metrics' => [
                'response_time' => ['label' => 'monitoring.metrics.response_time', 'type' => 'duration'],
                'memory_used' => ['label' => 'monitoring.metrics.memory_used', 'type' => 'bytes'],
            ],
        ],

        'app' => [
            'name' => 'Laravel App',
            'type' => 'monitoring.types.application',
            'icon' => 'box',
            'group' => 'services',
            'check' => HttpCheck::class,
            'required_conditions' => ['unreachable', 'unexpected_status'],
            // "nginx" is the service name in docker-compose.yml. Laravel's
            // health route answers here, so this covers Nginx, PHP and Laravel.
            'options' => ['url' => 'http://nginx/up', 'connect_timeout' => 2, 'timeout' => 4],
            'primary_metric' => 'response_time',
            'metrics' => [
                'response_time' => ['label' => 'monitoring.metrics.response_time', 'type' => 'duration'],
                'http_status' => ['label' => 'monitoring.metrics.http_status', 'type' => 'text'],
            ],
        ],

        'nginx' => [
            'name' => 'Nginx',
            'type' => 'monitoring.types.web_server',
            'icon' => 'globe',
            'group' => 'services',
            'check' => HttpCheck::class,
            'required_conditions' => ['unreachable', 'unexpected_status'],
            // A static file, so it works even when PHP does not.
            'options' => ['url' => 'http://nginx/robots.txt', 'connect_timeout' => 2, 'timeout' => 4],
            'primary_metric' => 'response_time',
            'metrics' => [
                'response_time' => ['label' => 'monitoring.metrics.response_time', 'type' => 'duration'],
                'http_status' => ['label' => 'monitoring.metrics.http_status', 'type' => 'text'],
            ],
        ],

        'queue' => [
            'name' => 'Queue Worker',
            'type' => 'monitoring.types.queue',
            'icon' => 'list-todo',
            'group' => 'services',
            // A required worker that never reported becomes critical, an
            // optional one stays unknown.
            'required' => $required(env('MONITORING_QUEUE_REQUIRED')),
            'check' => QueueWorkerCheck::class,
            'required_conditions' => ['heartbeat_stale'],
            // Seconds since the last sign of any worker.
            'thresholds' => ['heartbeat_age' => ['critical' => 180]],
            'primary_metric' => 'pending_jobs',
            'metrics' => [
                'pending_jobs' => ['label' => 'monitoring.metrics.pending_jobs', 'type' => 'number'],
                'failed_jobs' => ['label' => 'monitoring.metrics.failed_jobs', 'type' => 'number'],
                'last_heartbeat' => ['label' => 'monitoring.metrics.last_heartbeat', 'type' => 'timestamp'],
            ],
        ],

        'scheduler' => [
            'name' => 'Scheduler',
            'type' => 'monitoring.types.scheduler',
            'icon' => 'calendar-clock',
            'group' => 'services',
            'check' => SchedulerCheck::class,
            'required_conditions' => ['heartbeat_stale', 'paused'],
            'primary_metric' => 'last_heartbeat',
            'metrics' => [
                'last_heartbeat' => ['label' => 'monitoring.metrics.last_heartbeat', 'type' => 'timestamp'],
            ],
        ],

        'backup' => [
            'name' => 'monitoring.targets.backup',
            'type' => 'monitoring.types.backup',
            'icon' => 'archive',
            'group' => 'resources',
            'required' => $required(env('MONITORING_BACKUP_REQUIRED')),
            'check' => null,
            'interval' => 300,
            'thresholds' => [
                // Seconds since the last successful backup, the start of a
                // running one and the last successful restore test.
                'backup_age' => ['warning' => 26 * 3600, 'critical' => 50 * 3600],
                'running_time' => ['warning' => 2 * 3600],
                'restore_test_age' => ['warning' => 8 * 86400],
            ],
            'primary_metric' => 'last_success',
            'metrics' => [
                'last_success' => ['label' => 'monitoring.metrics.last_success', 'type' => 'timestamp'],
                'backup_size' => ['label' => 'monitoring.metrics.backup_size', 'type' => 'bytes'],
                'restore_verified' => ['label' => 'monitoring.metrics.restore_verified', 'type' => 'timestamp'],
            ],
        ],

    ],

];
