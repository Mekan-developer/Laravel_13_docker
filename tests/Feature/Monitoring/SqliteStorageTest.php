<?php

namespace Tests\Feature\Monitoring;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class SqliteStorageTest extends TestCase
{
    use RefreshDatabase, StorageTests;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo($this->time());
    }

    public function test_without_postgresql_the_default_connection_is_used()
    {
        $this->heartbeats();

        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertNull(config('database.connections.monitoring'));
    }

    public function test_the_migrations_run_with_those_of_the_application()
    {
        $this->assertTrue(Schema::hasTable('users'));
        $this->assertTrue(Schema::hasTable('monitoring_heartbeats'));
        $this->assertTrue(Schema::hasTable('monitoring_target_states'));
    }
}
