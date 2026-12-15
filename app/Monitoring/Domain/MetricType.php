<?php

declare(strict_types=1);

namespace App\Monitoring\Domain;

enum MetricType: string
{
    case Number = 'number';
    case Percent = 'percent';
    case Duration = 'duration';
    case Bytes = 'bytes';
    case Usage = 'usage';
    case Timestamp = 'timestamp';
    case Text = 'text';
}
