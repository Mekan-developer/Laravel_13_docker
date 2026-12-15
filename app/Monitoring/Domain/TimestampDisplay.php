<?php

declare(strict_types=1);

namespace App\Monitoring\Domain;

enum TimestampDisplay: string
{
    case Since = 'since';
    case Until = 'until';
}
