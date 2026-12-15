<?php

declare(strict_types=1);

namespace App\Monitoring\Domain;

use DateTimeImmutable;

/**
 * When a component reported that it is alive, for the first and the last time.
 * It proves nothing about the work the component is supposed to do.
 */
final readonly class Heartbeat
{
    public function __construct(
        public DateTimeImmutable $firstBeatAt,
        public DateTimeImmutable $lastBeatAt,
    ) {}
}
