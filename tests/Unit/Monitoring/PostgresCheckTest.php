<?php

namespace Tests\Unit\Monitoring;

use App\Monitoring\Checks\PostgresCheck;
use App\Monitoring\Checks\SingleAttemptPostgresConnector;
use App\Monitoring\Domain\CheckFailureReason;
use App\Monitoring\Domain\MetricUnavailableReason;
use App\Monitoring\Domain\MonitoringStatus;
use App\Monitoring\Domain\Target;
use Illuminate\Config\Repository;
use PDO;
use PDOException;
use PDOStatement;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;

/**
 * Queries are answered by a stub. Only two tests use the real client, and they
 * talk to a local socket instead of PostgreSQL.
 */
class PostgresCheckTest extends CheckTestCase
{
    private const STATISTICS = ['connections' => 6, 'max_connections' => 100, 'database_size' => 8263347];

    public function test_it_measures_the_response_time_the_connections_and_the_size()
    {
        $target = $this->database();

        $result = $this->check(['alive' => 1], self::STATISTICS)->run($target);
        [$responseTime, $connections, $size] = $target->metricsFrom($result);

        $this->assertNotNull($result->responseTimeMs);
        $this->assertSame(['ms' => $result->responseTimeMs], $responseTime->data);
        $this->assertSame(['used' => 6, 'limit' => 100, 'unit' => 'count'], $connections->data);
        $this->assertSame(['value' => 8263347], $size->data);
        $this->assertStatus(MonitoringStatus::Healthy, $target, $result);
    }

    public function test_a_measured_zero_is_not_missing()
    {
        $target = $this->database();

        $result = $this->check(['alive' => 1], [...self::STATISTICS, 'connections' => 0])->run($target);

        $this->assertSame(0, $target->metricsFrom($result)[1]->data['used'] ?? null);
    }

    public function test_the_connection_is_limited_by_the_client_and_queries_by_the_server()
    {
        $used = [];
        $connector = $this->createStub(SingleAttemptPostgresConnector::class);
        $connector->method('connect')->willReturnCallback(function (array $settings) use (&$used) {
            $used = $settings;

            return $this->pdo(['alive' => 1], self::STATISTICS);
        });

        (new PostgresCheck($this->config(), $connector))->run($this->database(connectTimeout: 3, queryTimeout: 1.5));

        $this->assertSame([PDO::ATTR_TIMEOUT => 3], $used['options']);
        $this->assertSame(['statement_timeout' => 1500], $used['server_options']);
        $this->assertSame('db.internal.example', $used['host']);
        // Setting it would take a query of its own.
        $this->assertArrayNotHasKey('search_path', $used);
    }

    #[DataProvider('connectionErrors')]
    public function test_a_failed_connection_is_critical(string $message, string $reason)
    {
        $connector = $this->createStub(SingleAttemptPostgresConnector::class);
        $connector->method('connect')->willThrowException(new PDOException($message));
        $target = $this->database();

        $this->assertUnreachable($reason, $target, (new PostgresCheck($this->config(), $connector))->run($target));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function connectionErrors(): array
    {
        $prefix = 'SQLSTATE[08006] [7] connection to server at "db.internal.example", port 5432 failed: ';

        return [
            'refused' => [$prefix.'Connection refused', 'connection_failed'],
            'wrong password' => [$prefix.'FATAL: password authentication failed for user "secret-user"', 'connection_failed'],
            'missing database' => [$prefix.'FATAL: database "secret-database" does not exist', 'connection_failed'],
            'unknown host' => ['SQLSTATE[08006] [7] could not translate host name "db.internal.example"', 'connection_failed'],
            'timeout' => [$prefix.'timeout expired', 'timeout'],
        ];
    }

    /**
     * Windows retries for two seconds before it reports a refused connection,
     * so the limit has to be longer than that.
     */
    #[RequiresPhpExtension('pdo_pgsql')]
    public function test_the_real_client_reports_a_refused_connection()
    {
        $target = $this->database(connectTimeout: 10);
        $check = new PostgresCheck($this->config('127.0.0.1', ScriptedServer::closedPort()), new SingleAttemptPostgresConnector);

        $this->assertUnreachable('connection_failed', $target, $check->run($target));
    }

    #[RequiresPhpExtension('pdo_pgsql')]
    public function test_the_real_client_gives_up_on_a_silent_server_after_a_single_time_limit()
    {
        $server = new ScriptedServer;
        $target = $this->database(connectTimeout: 2);
        $check = new PostgresCheck($this->config('127.0.0.1', $server->port), new SingleAttemptPostgresConnector);

        $result = $this->assertTakes(1.9, 3, fn () => $check->run($target));

        $this->assertUnreachable('timeout', $target, $result);
    }

    public function test_the_connector_does_not_try_twice()
    {
        $connector = new class extends SingleAttemptPostgresConnector
        {
            public int $attempts = 0;

            protected function createPdoConnection($dsn, $username, $password, $options)
            {
                $this->attempts++;

                // Laravel repeats the attempt after this error.
                throw new PDOException('SQLSTATE[08006] [7] could not translate host name "db.internal.example"');
            }
        };
        $target = $this->database();

        $this->assertUnreachable(
            'connection_failed',
            $target,
            (new PostgresCheck($this->config(), $connector))->run($target),
        );
        $this->assertSame(1, $connector->attempts);
    }

    /**
     * @param  list<array<string, mixed>|string>  $answers
     */
    #[DataProvider('queryErrors')]
    public function test_a_query_that_is_not_answered_is_critical(array $answers, string $reason)
    {
        $target = $this->database();

        $this->assertUnreachable($reason, $target, $this->check(...$answers)->run($target));
    }

    /**
     * @return array<string, array{list<array<string, mixed>|string>, string}>
     */
    public static function queryErrors(): array
    {
        return [
            'first query, time limit' => [['57014'], 'timeout'],
            'first query, lost connection' => [['HY000'], 'connection_failed'],
            'first query, any other error' => [['42501'], 'connection_failed'],
            'second query, time limit' => [[['alive' => 1], '57014'], 'timeout'],
            'second query, lost connection' => [[['alive' => 1], 'HY000'], 'connection_failed'],
            'second query, server shutting down' => [[['alive' => 1], '57P01'], 'connection_failed'],
        ];
    }

    #[DataProvider('invalidAnswers')]
    public function test_an_invalid_answer_fails_the_check(mixed $row)
    {
        $this->assertFails(CheckFailureReason::InvalidData, $this->check($row), $this->database());
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function invalidAnswers(): array
    {
        return [
            'no row' => [false],
            'empty row' => [[]],
            'null' => [['alive' => null]],
            'another value' => [['alive' => 2]],
            'another type' => [['alive' => '1']],
        ];
    }

    /**
     * @param  list<int>  $missing
     */
    #[DataProvider('missingStatistics')]
    public function test_statistics_that_are_not_reported_stay_empty(mixed $statistics, array $missing)
    {
        $target = $this->database();

        $result = $this->check(['alive' => 1], $statistics)->run($target);

        foreach ($target->metricsFrom($result) as $index => $metric) {
            in_array($index, $missing, true)
                ? $this->assertUnavailable(MetricUnavailableReason::Failed, $metric)
                : $this->assertTrue($metric->isAvailable(), $metric->key);
        }

        $this->assertStatus(MonitoringStatus::Healthy, $target, $result);
    }

    /**
     * @return array<string, array{mixed, list<int>}>
     */
    public static function missingStatistics(): array
    {
        return [
            'not permitted' => ['42501', [1, 2]],
            'no row' => [false, [1, 2]],
            'no connections' => [[...self::STATISTICS, 'connections' => null], [1]],
            'no limit' => [[...self::STATISTICS, 'max_connections' => null], [1]],
            'limit of zero' => [[...self::STATISTICS, 'max_connections' => 0], [1]],
            'no size' => [[...self::STATISTICS, 'database_size' => null], [2]],
            'invalid size' => [[...self::STATISTICS, 'database_size' => 'large'], [2]],
            'negative values' => [['connections' => -1, 'max_connections' => 100, 'database_size' => -1], [1, 2]],
        ];
    }

    /**
     * @param  array<string, mixed>  $options
     */
    #[DataProvider('misconfigurations')]
    public function test_a_misconfigured_check_fails(array $options)
    {
        $this->assertFails(
            CheckFailureReason::InternalError,
            $this->check(['alive' => 1], self::STATISTICS),
            $this->target('database', $options),
        );
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function misconfigurations(): array
    {
        $limits = ['connect_timeout' => 2, 'query_timeout' => 1];

        return [
            'no options' => [[]],
            'unknown connection' => [['connection' => 'missing', ...$limits]],
            'another driver' => [['connection' => 'sqlite', ...$limits]],
            'no query timeout' => [['connection' => 'pgsql', 'connect_timeout' => 2]],
            'unlimited connect timeout' => [['connection' => 'pgsql', ...$limits, 'connect_timeout' => 0]],
        ];
    }

    /**
     * A string is the SQLSTATE a query fails with, anything else the fetched row.
     */
    private function check(mixed ...$answers): PostgresCheck
    {
        $connector = $this->createStub(SingleAttemptPostgresConnector::class);
        $connector->method('connect')->willReturn($this->pdo(...$answers));

        return new PostgresCheck($this->config(), $connector);
    }

    private function pdo(mixed ...$answers): PDO
    {
        $pdo = $this->createStub(PDO::class);
        $pdo->method('query')->willReturnCallback(function () use (&$answers) {
            $answer = array_shift($answers);

            if (is_string($answer)) {
                throw new class($answer) extends PDOException
                {
                    public function __construct(string $state)
                    {
                        parent::__construct("SQLSTATE[{$state}]: secret-user@db.internal.example/secret-database");

                        $this->code = $state;
                    }
                };
            }

            $statement = $this->createStub(PDOStatement::class);
            $statement->method('fetch')->willReturn($answer);

            return $statement;
        });

        return $pdo;
    }

    private function config(string $host = 'db.internal.example', int $port = 5432): Repository
    {
        return new Repository(['database' => ['connections' => [
            'pgsql' => [
                'driver' => 'pgsql',
                'host' => $host,
                'port' => $port,
                'database' => 'secret-database',
                'username' => 'secret-user',
                'password' => 'secret-password',
                'search_path' => 'public',
            ],
            'sqlite' => ['driver' => 'sqlite', 'database' => ':memory:'],
        ]]]);
    }

    private function database(int|float $connectTimeout = 2, int|float $queryTimeout = 1): Target
    {
        return $this->target('database', [
            'connection' => 'pgsql',
            'connect_timeout' => $connectTimeout,
            'query_timeout' => $queryTimeout,
        ]);
    }
}
