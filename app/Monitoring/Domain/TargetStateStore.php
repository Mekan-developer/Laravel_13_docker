<?php

declare(strict_types=1);

namespace App\Monitoring\Domain;

use DateTimeImmutable;

interface TargetStateStore
{
    /**
     * Store what a completed run of the collector found out, together with the
     * heartbeat of the collector: either everything is stored or nothing is.
     * Checks must be finished before this is called.
     *
     * An observation that is older than the stored one is ignored. A status
     * that is unknown keeps the last known one.
     *
     * @param  string  $runId  UUID of the run.
     * @param  list<TargetObservation>  $observations  At most one per target.
     */
    public function saveRun(string $runId, array $observations, DateTimeImmutable $completedAt): void;

    /**
     * @return array<string, TargetState> Keyed by target id. Targets that were never checked are missing.
     */
    public function all(): array;
}
