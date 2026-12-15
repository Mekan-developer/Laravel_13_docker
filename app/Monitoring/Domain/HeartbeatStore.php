<?php

declare(strict_types=1);

namespace App\Monitoring\Domain;

use DateTimeImmutable;

interface HeartbeatStore
{
    /**
     * A beat that is older than the stored one is ignored.
     */
    public function record(HeartbeatComponent $component, DateTimeImmutable $at): void;

    /**
     * Null when the component never reported.
     */
    public function find(HeartbeatComponent $component): ?Heartbeat;
}
