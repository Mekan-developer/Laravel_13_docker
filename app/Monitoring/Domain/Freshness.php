<?php

declare(strict_types=1);

namespace App\Monitoring\Domain;

enum Freshness: string
{
    case Fresh = 'fresh';
    case Stale = 'stale';
}
