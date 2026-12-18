<?php

declare(strict_types=1);

namespace App\Monitoring\Services;

/**
 * Lets the operating system end this process, even when its parent is gone and
 * PHP is blocked inside a client library. A signal handler in PHP would prevent
 * that, so none may be installed for SIGALRM. It needs the pcntl extension: on
 * Windows, and on Linux without it, nothing happens.
 */
final class ProcessDeadline
{
    /**
     * Replaces the previous deadline.
     */
    public static function set(int $seconds): void
    {
        if (! function_exists('pcntl_alarm')) {
            return;
        }

        pcntl_alarm($seconds);
    }
}
