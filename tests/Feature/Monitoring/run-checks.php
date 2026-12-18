<?php

/**
 * A collector that gets killed, for CheckCommandTest. It runs the given targets
 * with run-check.php and never ends by itself within the test.
 */

use App\Monitoring\Domain\Target;
use App\Monitoring\Services\CheckRunner;
use App\Monitoring\Services\ResultSerializer;
use Tests\Unit\Monitoring\FakeCheck;

require __DIR__.'/../../../vendor/autoload.php';

(new CheckRunner([PHP_BINARY, __DIR__.'/run-check.php'], new ResultSerializer, 60, 60))->run(
    '0199aaaa-bbbb-7ccc-8ddd-eeeeeeeeeeee',
    array_map(
        fn (string $id) => new Target($id, $id, 'type', 'icon', 'services', true, FakeCheck::class, 60, ['unreachable']),
        array_slice($argv, 1),
    ),
    60,
);
