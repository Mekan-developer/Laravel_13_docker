<?php

namespace Tests\Feature\Monitoring;

use App\Monitoring\Domain\HeartbeatComponent;
use App\Monitoring\Domain\TargetObservation;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;

class PostgresStorageTest extends PostgresTestCase
{
    use StorageTests;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo($this->time());
    }

    public function test_the_stores_use_a_limited_connection_to_the_dedicated_database()
    {
        $this->heartbeats();
        $connection = DB::connection('monitoring');

        $this->assertSame(self::DATABASE, $connection->scalar('select current_database()'));
        $this->assertSame('3s', $connection->scalar("select current_setting('statement_timeout')"));
        $this->assertSame('1s', $connection->scalar("select current_setting('lock_timeout')"));
        $this->assertNotSame(
            DB::connection('pgsql')->scalar('select pg_backend_pid()'),
            $connection->scalar('select pg_backend_pid()'),
        );
    }

    public function test_the_migrations_create_the_expected_columns_and_can_be_rolled_back()
    {
        $columns = fn (string $table): array => DB::table('information_schema.columns')
            ->where('table_name', $table)
            ->orderBy('ordinal_position')
            ->pluck('data_type', 'column_name')
            ->all();

        $time = 'timestamp with time zone';

        $this->assertSame(
            ['component' => 'character varying', 'first_beat_at' => $time, 'last_beat_at' => $time],
            $columns('monitoring_heartbeats'),
        );
        $this->assertSame([
            'target_id' => 'character varying',
            'run_id' => 'uuid',
            'state' => 'character varying',
            'attempted_at' => $time,
            'failure_reason' => 'character varying',
            'result' => 'jsonb',
            'last_known_status' => 'character varying',
            'last_healthy_at' => $time,
        ], $columns('monitoring_target_states'));

        $this->migrate('migrate:rollback');
        $this->assertFalse(Schema::hasTable('monitoring_heartbeats'));
        $this->assertFalse(Schema::hasTable('monitoring_target_states'));

        $this->migrate('migrate');
        $this->assertTrue(Schema::hasTable('monitoring_heartbeats'));
        $this->assertTrue(Schema::hasTable('monitoring_target_states'));
    }

    public function test_the_result_can_be_queried_as_json()
    {
        $this->states()->saveRun(self::RUN, [$this->healthy('redis')], $this->time());

        $this->assertSame('object', DB::scalar('select jsonb_typeof(result) from monitoring_target_states'));
        $this->assertSame('ok', DB::scalar("select result->'conditions'->0->>'outcome' from monitoring_target_states"));
    }

    public function test_the_time_zone_of_the_session_does_not_matter()
    {
        $this->heartbeats();

        DB::connection('monitoring')->statement("set time zone 'Asia/Tokyo'");
        $this->heartbeats()->record(HeartbeatComponent::Queue, $this->time());
        $this->states()->saveRun(self::RUN, [$this->healthy('redis')], $this->time());

        DB::connection('monitoring')->statement("set time zone 'America/New_York'");
        $heartbeat = $this->heartbeats()->find(HeartbeatComponent::Queue);

        $this->assertNotNull($heartbeat);
        $this->assertEquals($this->time(), $heartbeat->lastBeatAt);
        $this->assertSame('UTC', $heartbeat->lastBeatAt->getTimezone()->getName());
        $this->assertEquals($this->time(), $this->states()->all()['redis']->execution->attemptedAt);
    }

    /**
     * @param  array<string, string|null>  $values
     */
    #[DataProvider('contradictions')]
    public function test_the_database_rejects_contradictory_rows(array $values, string $sqlState)
    {
        $this->assertQueryFails($sqlState, fn () => DB::table('monitoring_target_states')->insert([
            'target_id' => 'redis', 'run_id' => self::RUN, 'attempted_at' => self::NOW, ...$values,
        ]));
    }

    /**
     * @return array<string, array{array<string, string|null>, string}>
     */
    public static function contradictions(): array
    {
        return [
            'completed without a result' => [['state' => 'completed'], '23514'],
            'completed with a reason' => [['state' => 'completed', 'result' => '{}', 'failure_reason' => 'timeout'], '23514'],
            'failed without a reason' => [['state' => 'failed'], '23514'],
            'failed with a result' => [['state' => 'failed', 'result' => '{}', 'failure_reason' => 'timeout'], '23514'],
            'unknown state' => [['state' => 'pending'], '23514'],
            'invalid run' => [['state' => 'failed', 'failure_reason' => 'timeout', 'run_id' => 'x'], '22P02'],
        ];
    }

    /**
     * The last target id is too long, so the database refuses its row after it
     * has accepted the first one.
     */
    public function test_a_run_that_fails_halfway_leaves_nothing_behind()
    {
        $this->assertRunFails('22001', [$this->healthy('app'), $this->healthy(str_repeat('x', 300))]);
        $this->assertNothingIsStored();

        // The connection is usable again.
        $this->states()->saveRun(self::RUN, [$this->healthy('app')], $this->time());
        $this->assertCount(1, $this->states()->all());
    }

    public function test_a_transaction_of_the_application_does_not_take_the_data_with_it()
    {
        DB::beginTransaction();
        $this->heartbeats()->record(HeartbeatComponent::Queue, $this->time());
        $this->states()->saveRun(self::RUN, [$this->healthy('redis')], $this->time());
        DB::rollBack();

        $this->assertNotNull($this->heartbeats()->find(HeartbeatComponent::Queue));
        $this->assertArrayHasKey('redis', $this->states()->all());
    }

    public function test_a_locked_row_is_given_up_after_a_second()
    {
        $this->states()->saveRun(self::RUN, [$this->healthy('redis', '-60 seconds')], $this->time('-60 seconds'));

        DB::beginTransaction();
        DB::table('monitoring_target_states')->lockForUpdate()->get();

        $startedAt = hrtime(true);
        $this->assertRunFails('55P03', [$this->healthy('app'), $this->healthy('redis')]);
        $this->assertLessThan(2.5, (hrtime(true) - $startedAt) / 1e9);

        DB::rollBack();

        $this->assertSame(['redis'], array_keys($this->states()->all()));
        $this->assertEquals(
            $this->time('-60 seconds'),
            $this->heartbeats()->find(HeartbeatComponent::Collector)?->lastBeatAt,
        );
    }

    /**
     * @param  list<TargetObservation>  $observations
     */
    private function assertRunFails(string $sqlState, array $observations): void
    {
        $this->assertQueryFails(
            $sqlState,
            fn () => $this->states()->saveRun(self::LATER_RUN, $observations, $this->time()),
        );
    }

    private function assertQueryFails(string $sqlState, callable $query): void
    {
        $code = null;

        try {
            $query();
        } catch (QueryException $e) {
            $code = $e->getCode();
        }

        $this->assertSame($sqlState, $code);
    }
}
