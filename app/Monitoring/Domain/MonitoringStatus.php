<?php

declare(strict_types=1);

namespace App\Monitoring\Domain;

enum MonitoringStatus: string
{
    case Healthy = 'healthy';
    case Warning = 'warning';
    case Critical = 'critical';
    case Unknown = 'unknown';
}
