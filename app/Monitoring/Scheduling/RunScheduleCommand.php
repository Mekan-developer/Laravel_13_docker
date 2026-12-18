<?php

declare(strict_types=1);

namespace App\Monitoring\Scheduling;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Console\Scheduling\ScheduleRunCommand;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Events\Dispatcher;

/**
 * Laravel's "schedule:run", except that it reads the pause and the interrupt
 * signal from the store that also holds the locks of scheduled tasks. In the
 * default cache a stopped Redis would prevent every task, monitoring included.
 *
 * A contextual binding is enough for the commands that send the signals, but
 * not here: it would also replace the cache that scheduled closures and unique
 * jobs get from the container.
 */
final class RunScheduleCommand extends ScheduleRunCommand
{
    public function __construct(private readonly Cache $signalStore)
    {
        parent::__construct();
    }

    public function handle(Schedule $schedule, Dispatcher $dispatcher, Cache $cache, ExceptionHandler $handler): void
    {
        parent::handle($schedule, $dispatcher, $this->signalStore, $handler);
    }

    /**
     * Same as Schedule::hasBeenInterruptedSince(), which always asks the default cache.
     */
    protected function shouldInterrupt(): bool
    {
        if (! Schedule::$interruptible) {
            return false;
        }

        $interruptedAt = $this->signalStore->get('illuminate:schedule:interrupt');

        return is_numeric($interruptedAt) && (int) $interruptedAt >= $this->startedAt->getTimestampMs();
    }
}
