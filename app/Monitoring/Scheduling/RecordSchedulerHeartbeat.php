<?php

declare(strict_types=1);

namespace App\Monitoring\Scheduling;

use App\Monitoring\Domain\ErrorOrigin;
use App\Monitoring\Domain\HeartbeatComponent;
use App\Monitoring\Domain\HeartbeatStore;
use Illuminate\Support\Facades\Date;
use Throwable;

/**
 * Proves that the scheduler is alive, and nothing about its other tasks. When
 * the heartbeat cannot be stored the task fails and the old one gets stale.
 */
final readonly class RecordSchedulerHeartbeat
{
    public function __construct(private HeartbeatStore $heartbeats) {}

    /**
     * @throws SchedulerHeartbeatFailed
     */
    public function __invoke(): void
    {
        try {
            $this->heartbeats->record(HeartbeatComponent::Scheduler, Date::now()->toDateTimeImmutable());
        } catch (Throwable $e) {
            throw new SchedulerHeartbeatFailed(ErrorOrigin::of($e));
        }
    }
}
