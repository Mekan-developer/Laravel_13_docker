<?php

declare(strict_types=1);

namespace App\Monitoring\Services;

use App\Monitoring\Domain\CheckExecution;
use App\Monitoring\Domain\CheckFailureReason;
use App\Monitoring\Domain\Target;
use Illuminate\Support\Facades\Date;

/**
 * Runs every check in a process of its own, because a client that hangs or a
 * crash cannot be handled from inside the same process. A check that does not
 * end in time is stopped, and its target becomes unknown instead of critical.
 */
final readonly class CheckRunner
{
    /** Until the process has loaded Laravel and is ready. */
    public const BOOT_SECONDS = 10;

    /** For the check itself, from the moment its process is ready. */
    public const CHECK_SECONDS = 5;

    private const POLL_MICROSECONDS = 10_000;

    /**
     * @param  list<string>  $command  Starts Artisan.
     */
    public function __construct(
        private array $command,
        private ResultSerializer $serializer,
        private float $bootSeconds = self::BOOT_SECONDS,
        private float $checkSeconds = self::CHECK_SECONDS,
        private int $concurrency = 4,
    ) {}

    /**
     * No process is left when it returns or throws.
     *
     * @param  string  $runId  UUID of the run.
     * @param  list<Target>  $targets  Configured targets.
     * @param  float  $seconds  For all checks together. Those that did not end by then have timed out.
     * @return array<string, CheckOutcome> One per target, keyed by its id.
     */
    public function run(string $runId, array $targets, float $seconds): array
    {
        $limit = CheckProcess::now() + $seconds;
        $outcomes = [];
        $running = [];

        try {
            while ($targets !== [] || $running !== []) {
                while ($targets !== [] && count($running) < $this->concurrency) {
                    $target = array_shift($targets);

                    if (CheckProcess::now() >= $limit) {
                        $outcomes[$target->id] = new CheckOutcome(
                            CheckExecution::failed(Date::now()->toDateTimeImmutable(), CheckFailureReason::Timeout),
                        );

                        continue;
                    }

                    $running[$target->id] = new CheckProcess(
                        $this->command,
                        $target,
                        $runId,
                        $this->serializer,
                        $this->bootSeconds,
                        $this->checkSeconds,
                        $limit,
                    );
                }

                foreach ($running as $id => $process) {
                    if (($outcome = $process->poll()) !== null) {
                        $outcomes[$id] = $outcome;
                        unset($running[$id]);
                    }
                }

                if ($running !== []) {
                    usleep(self::POLL_MICROSECONDS);
                }
            }
        } finally {
            foreach ($running as $process) {
                $process->stop();
            }
        }

        return $outcomes;
    }
}
