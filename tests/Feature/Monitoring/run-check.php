<?php

/**
 * Artisan for CheckCommandTest, with targets of the test instead of those in
 * config/monitoring.php. MONITORING_TEST is the directory of the test, which
 * holds them in test.json and gets a note with the id of this process.
 */

use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Symfony\Component\Console\Input\ArgvInput;

require __DIR__.'/../../../vendor/autoload.php';

// In unit tests Laravel does not connect the events of Symfony, which handle signals.
$_SERVER['APP_ENV'] = $_ENV['APP_ENV'] = 'local';

$directory = (string) getenv('MONITORING_TEST');
$test = json_decode((string) file_get_contents("{$directory}/test.json"), true, flags: JSON_THROW_ON_ERROR);
$app = require __DIR__.'/../../../bootstrap/app.php';

$app->afterBootstrapping(LoadConfiguration::class, function () use ($test) {
    config([
        'monitoring.targets' => $test['targets'],
        'database.connections.silent' => $test['connection'],
    ]);
});

// All providers are registered now, and the first of them would be booted next.
$app->booting(function () use ($directory, $test, $argv) {
    file_put_contents("{$directory}/{$argv[2]}.pid", getmypid());

    if ($argv[2] === 'blocked-boot') {
        ['port' => $port] = $test['connection'];
        new PDO("pgsql:host=127.0.0.1;port={$port};connect_timeout=25");
    }
});

exit($app->handleCommand(new ArgvInput));
