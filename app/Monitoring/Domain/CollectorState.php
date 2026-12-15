<?php

declare(strict_types=1);

namespace App\Monitoring\Domain;

enum CollectorState: string
{
    case Running = 'running';
    case Stopped = 'stopped';

    /** The scheduler never reported, or the first completion is still awaited. */
    case Never = 'never';
}
