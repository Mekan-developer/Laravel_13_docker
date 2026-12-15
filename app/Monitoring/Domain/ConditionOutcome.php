<?php

declare(strict_types=1);

namespace App\Monitoring\Domain;

enum ConditionOutcome: string
{
    case Ok = 'ok';
    case Warning = 'warning';
    case Critical = 'critical';
    case NotEvaluated = 'not_evaluated';
}
