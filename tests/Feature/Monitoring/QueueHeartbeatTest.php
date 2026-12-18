<?php

namespace Tests\Feature\Monitoring;

use App\Monitoring\Domain\Heartbeat;
use App\Monitoring\Domain\HeartbeatComponent;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Queue\Events\Looping;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class QueueHeartbeatTest extends TestCase
{
    use RefreshDatabase, StorageFixtures;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo($this->time());
    }

    public function test_a_real_worker_reports_while_the_queue_is_empty()
    {
        $this->work();

        $this->assertEquals($this->time(), $this->heartbeat()?->lastBeatAt);
        $this->assertSame(0, DB::table('jobs')->count());
    }

    public function test_a_worker_is_silent_in_maintenance_mode()
    {
        $this->app->maintenanceMode()->activate([]);

        try {
            $this->work();
        } finally {
            $this->app->maintenanceMode()->deactivate();
        }

        $this->assertNull($this->heartbeat());
    }

    public function test_a_worker_reports_once_a_minute()
    {
        foreach ([0 => 0, 3 => 0, 59 => 0, 60 => 60, 119 => 60, 121 => 121] as $now => $expected) {
            $this->loop($now);

            $this->assertEquals($this->time("+{$expected} seconds"), $this->heartbeat()?->lastBeatAt);
        }

        $this->assertEquals($this->time(), $this->heartbeat()?->firstBeatAt);
    }

    public function test_a_heartbeat_that_cannot_be_stored_does_not_stop_the_worker()
    {
        $messages = [];
        Event::listen(function (MessageLogged $message) use (&$messages) {
            $messages[] = $message;
        });

        Schema::rename('monitoring_heartbeats', 'moved');
        $this->loop(0);
        $this->loop(3);
        Schema::rename('moved', 'monitoring_heartbeats');

        $this->assertNull($this->heartbeat());
        $this->assertCount(1, $messages);
        $this->assertSame('The queue heartbeat could not be stored.', $messages[0]->message);
        $this->assertSame(['exception', 'file', 'line'], array_keys($messages[0]->context));
        $this->assertSame(QueryException::class, $messages[0]->context['exception']);

        $this->loop(60);
        $this->assertEquals($this->time('+60 seconds'), $this->heartbeat()?->lastBeatAt);
    }

    private function work(): void
    {
        $this->artisan('queue:work', ['connection' => 'database', '--stop-when-empty' => true, '--sleep' => 0])
            ->assertSuccessful()
            ->run();
    }

    /**
     * What the worker does before every job. It waits when a listener returns false.
     */
    private function loop(int $seconds): void
    {
        $this->travelTo($this->time("+{$seconds} seconds"));

        $this->assertNull($this->app->make(Dispatcher::class)->until(new Looping('database', 'default')));
    }

    private function heartbeat(): ?Heartbeat
    {
        return $this->heartbeats()->find(HeartbeatComponent::Queue);
    }
}
