<?php

declare(strict_types=1);

namespace App\Monitoring\Domain;

enum MetricUnavailableReason: string
{
    case NotCollected = 'not_collected';
    case NotSupported = 'not_supported';
    case Failed = 'failed';
}
