<?php

declare(strict_types=1);

namespace App\Monitoring\Domain;

enum ExecutionState: string
{
    case Pending = 'pending';
    case Completed = 'completed';
    case Failed = 'failed';
}
