<?php

declare(strict_types=1);

namespace App\Monitoring\Console;

use App\Monitoring\Domain\ErrorOrigin;
use App\Monitoring\Services\Collector;
use Illuminate\Console\Command;
use Illuminate\Contracts\Container\Container;
use Psr\Log\LoggerInterface;
use Throwable;

final class CollectCommand extends Command
{
    public const NAME = 'monitoring:collect';

    protected $signature = self::NAME;

    protected $description = 'Check the monitored targets and store the results';

    public function handle(Container $container, LoggerInterface $logger): int
    {
        try {
            $collected = $container->make(Collector::class)->run();
        } catch (Throwable $e) {
            // The message of a database error names the server, the database and the query.
            $logger->error('The monitoring collector failed.', get_object_vars(ErrorOrigin::of($e)));
            $this->components->error('The results could not be collected. The log says where the error occurred.');

            return self::FAILURE;
        }

        $this->components->info($collected ? 'The results have been stored.' : 'Another run is in progress.');

        return self::SUCCESS;
    }
}
