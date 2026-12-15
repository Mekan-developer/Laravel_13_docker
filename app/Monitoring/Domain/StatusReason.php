<?php

declare(strict_types=1);

namespace App\Monitoring\Domain;

/**
 * The rule that produced a target's status, so that callers can explain the
 * status without repeating the resolution logic.
 */
enum StatusReason: string
{
    case NotConfigured = 'not_configured';
    case Pending = 'pending';
    case CollectorNotRunning = 'collector_not_running';
    case Stale = 'stale';
    case CheckFailed = 'check_failed';
    case ConditionViolated = 'condition_violated';
    case IncompleteResult = 'incomplete_result';
    case ConditionsMet = 'conditions_met';
}
