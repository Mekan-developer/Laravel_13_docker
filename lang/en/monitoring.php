<?php

return [

    'groups' => [
        'services' => 'Services',
        'resources' => 'Resources',
    ],

    'targets' => [
        'backup' => 'Database backup',
    ],

    'types' => [
        'application' => 'Application',
        'backup' => 'Backup',
        'cache' => 'Cache and queue store',
        'database' => 'Database',
        'queue' => 'Background jobs',
        'scheduler' => 'Scheduled tasks',
        'web_server' => 'Web server',
    ],

    'metrics' => [
        'backup_size' => 'Backup size',
        'connections' => 'Connections',
        'database_size' => 'Database size',
        'failed_jobs' => 'Failed jobs',
        'http_status' => 'HTTP status',
        'last_heartbeat' => 'Last heartbeat',
        'last_success' => 'Last successful backup',
        'memory_used' => 'Memory used',
        'pending_jobs' => 'Pending jobs',
        'response_time' => 'Response time',
        'restore_verified' => 'Restore verified',
    ],

];
