<?php

namespace Tests\Feature\Monitoring;

use Illuminate\Support\Facades\DB;
use PDOException;
use Tests\Unit\Monitoring\ScriptedServer;

class PostgresSchedulerTest extends PostgresTestCase
{
    use SchedulerTests;

    protected function setUp(): void
    {
        parent::setUp();

        $this->useStoppedRedis();
        $this->travelTo($this->time());
    }

    public function test_signals_locks_and_the_heartbeat_are_rows_in_postgresql()
    {
        $this->addTask('once')->onOneServer()->evenWhenPaused();

        $this->artisan('schedule:pause')->assertSuccessful();
        $this->artisan('schedule:interrupt')->assertSuccessful();
        $this->runSchedule();

        $this->assertSame('pgsql', DB::connection()->getDriverName());
        $this->assertSame(self::DATABASE, DB::scalar('select current_database()'));
        $this->assertSame(2, DB::table('cache')->where('key', 'like', '%illuminate:schedule:%')->count());
        $this->assertSame(1, DB::table('cache_locks')->count());
        $this->assertSame(['scheduler'], DB::table('monitoring_heartbeats')->pluck('component')->all());
    }

    /**
     * Only the connection of the monitoring fails here. Windows retries for two
     * seconds before it reports a refused connection.
     */
    public function test_a_refused_connection_fails_the_heartbeat_only_and_is_logged_without_details()
    {
        $this->addTask('ordinary');
        $port = ScriptedServer::closedPort();
        config(['database.connections.monitoring' => [
            ...config('database.connections.pgsql'),
            'host' => '127.0.0.1',
            'port' => $port,
            'username' => 'secret-user',
        ]]);

        $log = $this->runScheduleWithFailingHeartbeat();

        $this->assertSame(['ordinary'], $this->ran);
        $this->assertSame(0, DB::table('monitoring_heartbeats')->count());

        $this->assertTrue(is_a($log->context['exception'], PDOException::class, true));
        $written = $log->message.json_encode($log->context);
        $this->assertStringNotContainsString('127.0.0.1', $written);
        $this->assertStringNotContainsString((string) $port, $written);
        $this->assertStringNotContainsString('secret-user', $written);
    }
}
