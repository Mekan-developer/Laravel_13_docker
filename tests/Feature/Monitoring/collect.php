<?php

/**
 * A collector for PostgresCollectorTest, in a process of its own. It gets the
 * directory of the test, says "ready" and waits for a line before it runs.
 */

use App\Monitoring\Services\CheckRunner;
use App\Monitoring\Services\Collector;
use App\Monitoring\Services\ResultSerializer;
use Illuminate\Contracts\Console\Kernel;
use Tests\Feature\Monitoring\PostgresTestCase;
use Tests\Unit\Monitoring\FakeCheck;

require __DIR__.'/../../../vendor/autoload.php';

$app = require __DIR__.'/../../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

PostgresTestCase::useDedicatedDatabase();

config(['monitoring.targets' => ['busy' => [
    'name' => 'busy',
    'type' => 'type',
    'group' => 'services',
    'check' => FakeCheck::class,
    'required_conditions' => ['unreachable'],
]]]);
$app->instance(CheckRunner::class, new CheckRunner([PHP_BINARY, __DIR__.'/fake-check.php', $argv[1]], new ResultSerializer, 20));
$collector = $app->make(Collector::class);

echo "ready\n";
fgets(STDIN);

echo $collector->run() ? "collected\n" : "skipped\n";
