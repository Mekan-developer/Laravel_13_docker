<?php

declare(strict_types=1);

namespace App\Monitoring\Domain;

enum CollectorStopCause: string
{
    case SchedulerStopped = 'scheduler_stopped';
    case CollectorFailing = 'collector_failing';
}
