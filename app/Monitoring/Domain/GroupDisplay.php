<?php

declare(strict_types=1);

namespace App\Monitoring\Domain;

enum GroupDisplay: string
{
    case Cards = 'cards';
    case Rows = 'rows';
}
