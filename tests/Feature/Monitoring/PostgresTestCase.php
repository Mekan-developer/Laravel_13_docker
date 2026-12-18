<?php

namespace Tests\Feature\Monitoring;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PDO;
use PDOException;
use RuntimeException;
use Tests\TestCase;

/**
 * Tests that need a real PostgreSQL. They write to a database of their own and
 * to no other: its name is fixed here and cannot come from the environment,
 * which only provides the server and the credentials. Create it once with
 *
 *     create database laravel_monitoring_testing;
 *
 * Without it the tests are skipped. Set MONITORING_POSTGRES_TESTS=required to
 * make them fail instead, as the CI does.
 */
abstract class PostgresTestCase extends TestCase
{
    public const DATABASE = 'laravel_monitoring_testing';

    private static bool $migrated = false;

    protected function setUp(): void
    {
        parent::setUp();

        try {
            self::useDedicatedDatabase();
        } catch (PDOException) {
            // The original message names the server and the user.
            $message = 'The PostgreSQL database ['.self::DATABASE.'] is not available.';

            getenv('MONITORING_POSTGRES_TESTS') === 'required' ? $this->fail($message) : $this->markTestSkipped($message);
        }

        if (! self::$migrated) {
            Schema::dropIfExists('monitoring_target_states');
            Schema::dropIfExists('monitoring_heartbeats');
            Schema::dropIfExists('cache');
            Schema::dropIfExists('cache_locks');
            Schema::dropIfExists('migrations');
            $this->migrate('migrate');

            self::$migrated = true;
        }

        DB::table('monitoring_target_states')->delete();
        DB::table('monitoring_heartbeats')->delete();
        DB::table('cache')->delete();
        DB::table('cache_locks')->delete();
    }

    /**
     * Every PostgreSQL connection of the application leads to the dedicated
     * database afterwards. The server itself has to confirm that.
     */
    public static function useDedicatedDatabase(): void
    {
        config([
            'database.default' => 'pgsql',
            'database.connections.pgsql.url' => null,
            'database.connections.pgsql.database' => self::DATABASE,
            'database.connections.pgsql.options' => [PDO::ATTR_TIMEOUT => 2],
            'database.connections.monitoring' => null,
        ]);

        DB::purge('pgsql');
        DB::purge('monitoring');

        if (DB::connection('pgsql')->scalar('select current_database()') !== self::DATABASE) {
            throw new RuntimeException('The tests are connected to the wrong database.');
        }
    }

    protected function migrate(string $command): void
    {
        $this->assertSame(0, Artisan::call($command, [
            '--database' => 'pgsql',
            '--path' => [
                app_path('Monitoring/migrations'),
                database_path('migrations/0001_01_01_000001_create_cache_table.php'),
            ],
            '--realpath' => true,
            '--force' => true,
        ]), Artisan::output());
    }
}
