<?php

declare(strict_types=1);

namespace App\Monitoring\Services;

use App\Monitoring\Domain\CheckExecution;
use App\Monitoring\Domain\CollectorHealth;
use App\Monitoring\Domain\HeartbeatComponent;
use App\Monitoring\Domain\HeartbeatStore;
use App\Monitoring\Domain\OverallHealth;
use App\Monitoring\Domain\StatusResolver;
use App\Monitoring\Domain\TargetHealth;
use App\Monitoring\Domain\TargetState;
use App\Monitoring\Domain\TargetStateStore;
use DateTimeImmutable;

/**
 * What is known about the infrastructure at one moment. It is resolved from the
 * stored results when it is read, so old results are noticed even when nothing
 * collects new ones.
 */
final readonly class HealthReport
{
    /**
     * @param  array<string, TargetHealth>  $targets  Keyed by target id, in the configured order.
     * @param  array<string, TargetState>  $states  Keyed by target id. Targets that were never checked are missing.
     */
    private function __construct(
        public OverallHealth $overall,
        public CollectorHealth $collector,
        public array $targets,
        public array $states,
    ) {}

    public static function read(
        TargetRegistry $registry,
        TargetStateStore $stateStore,
        HeartbeatStore $heartbeats,
        StatusResolver $resolver,
        DateTimeImmutable $now,
    ): self {
        $states = $stateStore->all();
        $collector = $resolver->resolveCollector(
            $heartbeats->find(HeartbeatComponent::Collector)?->lastBeatAt,
            $heartbeats->find(HeartbeatComponent::Scheduler),
            $now,
        );

        $targets = [];

        foreach ($registry->targets as $id => $target) {
            $state = $states[$id] ?? null;

            $targets[$id] = $resolver->resolveTarget(
                $target,
                $state === null ? CheckExecution::pending() : $state->execution,
                $state?->lastKnownStatus,
                $collector,
                $now,
            );
        }

        return new self($resolver->resolveOverall(array_values($targets), $collector), $collector, $targets, $states);
    }
}
