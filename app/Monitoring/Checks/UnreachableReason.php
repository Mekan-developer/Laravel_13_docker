<?php

declare(strict_types=1);

namespace App\Monitoring\Checks;

/**
 * Why a target is unreachable. Conditions carry these codes instead of the
 * original error message, which may contain addresses or credentials.
 */
enum UnreachableReason: string
{
    case ConnectionFailed = 'connection_failed';
    case Timeout = 'timeout';
}
