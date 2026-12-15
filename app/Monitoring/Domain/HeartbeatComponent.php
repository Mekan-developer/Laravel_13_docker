<?php

declare(strict_types=1);

namespace App\Monitoring\Domain;

enum HeartbeatComponent: string
{
    case Scheduler = 'scheduler';

    /** Beats only when a run completed and its results were stored. */
    case Collector = 'collector';

    /** At least one worker is alive. It does not tell how many are. */
    case Queue = 'queue';
}
