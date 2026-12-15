<?php

/**
 * A second collector for PostgresConcurrencyTest, in a process of its own. It
 * gets the run, the time and the targets as arguments, says "ready", waits for
 * a line and then stores a healthy result for every target.
 */

use App\Monitoring\Domain\CheckExecution;
use App\Monitoring\Domain\CheckResult;
use App\Monitoring\Domain\MonitoringStatus;
use App\Monitoring\Domain\TargetObservation;
use App\Monitoring\Domain\TargetStateStore;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\QueryException;
use Tests\Feature\Monitoring\PostgresTestCase;

require __DIR__.'/../../../vendor/autoload.php';

$app = require __DIR__.'/../../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

PostgresTestCase::useDedicatedDatabase();

$store = $app->make(TargetStateStore::class);
$at = new DateTimeImmutable($argv[2]);

$observations = array_map(fn (string $target) => new TargetObservation(
    $target,
    CheckExecution::completed($at, new CheckResult([])),
    MonitoringStatus::Healthy,
), array_slice($argv, 3));

echo "ready\n";
fgets(STDIN);

try {
    $store->saveRun($argv[1], $observations, $at);

    echo "saved\n";
} catch (QueryException $e) {
    echo 'failed with ', $e->getCode(), "\n";
}
