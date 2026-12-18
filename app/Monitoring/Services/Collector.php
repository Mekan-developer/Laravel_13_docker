<?php

declare(strict_types=1);

namespace App\Monitoring\Services;

use App\Monitoring\Domain\CheckExecution;
use App\Monitoring\Domain\CheckFailureReason;
use App\Monitoring\Domain\CollectorHealth;
use App\Monitoring\Domain\CollectorState;
use App\Monitoring\Domain\MonitoringStatus;
use App\Monitoring\Domain\StatusResolver;
use App\Monitoring\Domain\Target;
use App\Monitoring\Domain\TargetObservation;
use App\Monitoring\Domain\TargetStateStore;
use DateTimeImmutable;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;
use Psr\Log\LoggerInterface;

/**
 * Checks every target that is due and stores the results. A check that fails
 * is a result too: only a run that cannot store anything has failed.
 */
final readonly class Collector
{
    /** For the whole process, see ProcessDeadline. */
    public const SECONDS = 40;

    /** The rest is for starting the process and for the database. */
    private const CHECK_SECONDS = 30;

    /**
     * Longer than a run, and shorter than the time until the next one. The lock
     * of a run that crashed is gone by then.
     */
    private const LOCK_SECONDS = 50;

    /** Runs do not start exactly on time, and a check must not miss its turn because of that. */
    private const TOLERANCE_SECONDS = 30;

    public function __construct(
        private TargetRegistry $registry,
        private CheckRunner $runner,
        private TargetStateStore $states,
        private StatusResolver $resolver,
        private LockProvider $locks,
        private LoggerInterface $logger,
    ) {}

    /**
     * @return bool False when another run is in progress, which nothing records.
     */
    public function run(): bool
    {
        $lock = $this->locks->lock('monitoring:collector', self::LOCK_SECONDS);

        if (! $lock->get()) {
            return false;
        }

        try {
            $this->collect((string) Str::uuid7());
        } finally {
            $lock->release();
        }

        return true;
    }

    private function collect(string $runId): void
    {
        $now = Date::now()->toDateTimeImmutable();
        $states = $this->states->all();

        $targets = array_filter($this->registry->targets, fn (Target $target) => $target->check !== null
            && $this->isDue($target, ($states[$target->id] ?? null)?->execution->attemptedAt, $now));

        $outcomes = $this->runner->run($runId, array_values($targets), self::CHECK_SECONDS);

        $this->states->saveRun($runId, array_map(fn (Target $target) => new TargetObservation(
            $target->id,
            $outcomes[$target->id]->execution,
            $this->status($target, $outcomes[$target->id]->execution, $now),
        ), array_values($targets)), Date::now()->toDateTimeImmutable());

        foreach ($targets as $target) {
            $this->logInternalError($runId, $target, $outcomes[$target->id]);
        }
    }

    private function isDue(Target $target, ?DateTimeImmutable $attemptedAt, DateTimeImmutable $now): bool
    {
        return $attemptedAt === null
            || abs($now->getTimestamp() - $attemptedAt->getTimestamp()) >= $target->intervalSeconds - self::TOLERANCE_SECONDS;
    }

    /**
     * The status of this execution alone: it is fresh, and the collector is running.
     */
    private function status(Target $target, CheckExecution $execution, DateTimeImmutable $now): MonitoringStatus
    {
        $at = $execution->attemptedAt ?? $now;

        return $this->resolver
            ->resolveTarget($target, $execution, null, new CollectorHealth(CollectorState::Running, null, $at), $at)
            ->status;
    }

    /**
     * Neither a message nor the output of the process, because they may contain
     * credentials. There is no origin when the process crashed.
     */
    private function logInternalError(string $runId, Target $target, CheckOutcome $outcome): void
    {
        if ($outcome->execution->failureReason !== CheckFailureReason::InternalError) {
            return;
        }

        $this->logger->error('A monitoring check could not be carried out.', [
            'target' => $target->id,
            'check' => $target->check,
            'run' => $runId,
            ...($outcome->origin === null ? [] : get_object_vars($outcome->origin)),
        ]);
    }
}
