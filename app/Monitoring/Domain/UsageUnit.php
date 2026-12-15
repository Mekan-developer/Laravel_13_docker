<?php

declare(strict_types=1);

namespace App\Monitoring\Domain;

enum UsageUnit: string
{
    case Bytes = 'bytes';
    case Count = 'count';
}
