<?php

namespace Tests\Feature\Monitoring;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Sleep;
use Tests\TestCase;

class SqliteSchedulerTest extends TestCase
{
    use RefreshDatabase, SchedulerTests;

    protected function setUp(): void
    {
        parent::setUp();

        $this->useStoppedRedis();
        $this->travelTo($this->time());
    }

    public function test_the_scheduler_has_a_store_of_its_own_while_the_default_stays_as_configured()
    {
        $this->assertSame(['redis', 'database'], $this->configuredStores(['CACHE_STORE' => 'redis']));
        $this->assertSame(['redis', 'file'], $this->configuredStores(['CACHE_STORE' => 'redis', 'SCHEDULE_CACHE_STORE' => 'file']));
    }

    public function test_interrupts_are_ignored_when_the_application_disabled_them()
    {
        Sleep::fake(syncWithCarbon: true);
        Artisan::call('schedule:interrupt');
        $this->schedule()->call(fn () => $this->ran[] = 'repeated')->everySecond();
        Schedule::$interruptible = false;

        try {
            $this->runSchedule();
        } finally {
            Schedule::$interruptible = true;
        }

        $this->assertGreaterThan(50, count($this->ran));
    }

    /**
     * Loads the configuration file again, with the given environment.
     *
     * @param  array<string, string>  $environment
     * @return array{string, string} The default store and the one of the scheduler.
     */
    private function configuredStores(array $environment): array
    {
        $server = $_SERVER;
        $_SERVER = [...$_SERVER, ...$environment];

        try {
            $config = require config_path('cache.php');
        } finally {
            $_SERVER = $server;
        }

        return [$config['default'], $config['schedule_store']];
    }
}
