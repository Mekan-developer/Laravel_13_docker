<?php

declare(strict_types=1);

namespace App\Monitoring\Queue;

use App\Monitoring\Domain\ErrorOrigin;
use App\Monitoring\Domain\HeartbeatComponent;
use App\Monitoring\Domain\HeartbeatStore;
use DateTimeImmutable;
use Illuminate\Support\Facades\Date;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Called by a queue worker before it looks for the next job, so it also works
 * while the queue is empty. All workers share one heartbeat: it proves that at
 * least one of them is alive.
 *
 * "queue:work" does this, but not in maintenance mode, and neither
 * "queue:listen" nor "queue:work --once" ever do.
 */
final class RecordQueueHeartbeat
{
    private const INTERVAL_SECONDS = 60;

    private ?DateTimeImmutable $attemptedAt = null;

    public function __construct(
        private readonly HeartbeatStore $heartbeats,
        private readonly LoggerInterface $logger,
    ) {}

    public function __invoke(): void
    {
        $now = Date::now()->toDateTimeImmutable();

        if ($this->attemptedAt !== null
            && abs($now->getTimestamp() - $this->attemptedAt->getTimestamp()) < self::INTERVAL_SECONDS) {
            return;
        }

        // A failed attempt counts too, so that a broken database does not slow down every job.
        $this->attemptedAt = $now;

        try {
            $this->heartbeats->record(HeartbeatComponent::Queue, $now);
        } catch (Throwable $e) {
            // The worker goes on. Its old heartbeat gets stale.
            $this->logger->error('The queue heartbeat could not be stored.', get_object_vars(ErrorOrigin::of($e)));
        }
    }
}
