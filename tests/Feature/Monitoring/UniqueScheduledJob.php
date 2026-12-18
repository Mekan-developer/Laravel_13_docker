<?php

namespace Tests\Feature\Monitoring;

use Closure;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class UniqueScheduledJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public static ?Closure $whileRunning = null;

    public function handle(): void
    {
        (self::$whileRunning)();
    }
}
