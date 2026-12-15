<?php

namespace Tests\Unit\Monitoring;

use App\Monitoring\Checks\RedisCheck;
use App\Monitoring\Domain\CheckFailureReason;
use App\Monitoring\Domain\MetricUnavailableReason;
use App\Monitoring\Domain\MonitoringStatus;
use App\Monitoring\Domain\Target;
use ErrorException;
use Illuminate\Config\Repository;
use Illuminate\Redis\Connectors\PhpRedisConnector;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use RedisException;

/**
 * The real client talks to a scripted local server, never to Redis.
 */
#[RequiresPhpExtension('redis')]
class RedisCheckTest extends CheckTestCase
{
    private const PONG = "$10\r\nmonitoring\r\n";

    public function test_it_measures_the_response_time_and_the_memory()
    {
        $server = new ScriptedServer(self::PONG, self::bulk("# Memory\r\nused_memory:1048576\r\nmaxmemory:0\r\n"));
        $target = $this->redis();

        $result = $this->check($server->port)->run($target);
        [$responseTime, $memory] = $target->metricsFrom($result);

        $this->assertSame(['ms' => $result->responseTimeMs], $responseTime->data);
        $this->assertGreaterThan(0, $result->responseTimeMs);
        $this->assertSame(['value' => 1048576], $memory->data);
        $this->assertStatus(MonitoringStatus::Healthy, $target, $result);
    }

    public function test_the_password_is_sent_first_and_is_not_reported()
    {
        $server = new ScriptedServer("+OK\r\n", self::PONG, self::bulk("used_memory:1\r\n"));
        $target = $this->redis();

        $result = $this->check($server->port, ['password' => 'secret-password'])->run($target);

        $this->assertStatus(MonitoringStatus::Healthy, $target, $result);
        $this->assertNoSecrets((string) json_encode($result));
    }

    public function test_a_refused_connection_is_critical()
    {
        $target = $this->redis();

        $this->assertUnreachable(
            'connection_failed',
            $target,
            $this->check(ScriptedServer::closedPort())->run($target),
        );
    }

    public function test_a_host_name_that_cannot_be_resolved_is_critical()
    {
        $connector = $this->createStub(PhpRedisConnector::class);
        $connector->method('connect')->willReturnCallback(function () {
            // Looking the name up takes longer than the time limit.
            usleep(20_000);

            $warning = new ErrorException('Redis::connect(): getaddrinfo for db.internal.example failed');

            throw new RedisException('getaddrinfo for db.internal.example failed', 0, $warning);
        });
        $target = $this->redis(readTimeout: 0.01);

        $this->assertUnreachable('connection_failed', $target, $this->check(6379, connector: $connector)->run($target));
    }

    /**
     * Laravel's own connection repeats PING here and takes twice as long.
     *
     * @param  list<string>  $answers
     * @param  array<string, mixed>  $settings
     */
    #[DataProvider('silentServers')]
    public function test_a_server_that_stops_answering_is_critical_after_a_single_time_limit(array $answers, array $settings)
    {
        $server = new ScriptedServer(...$answers);
        $target = $this->redis(readTimeout: 0.5);
        $check = $this->check($server->port, $settings);

        $result = $this->assertTakes(0.45, 0.95, fn () => $check->run($target));

        $this->assertUnreachable('timeout', $target, $result);
    }

    /**
     * @return array<string, array{list<string>, array<string, mixed>}>
     */
    public static function silentServers(): array
    {
        return [
            'on the password' => [[], ['password' => 'secret-password']],
            'on the first command' => [[], []],
            'with the retries the application uses' => [[], ['max_retries' => 3, 'backoff_base' => 100, 'backoff_cap' => 1000]],
            'on the second command' => [[self::PONG], []],
        ];
    }

    /**
     * @param  list<string>  $answers
     */
    #[DataProvider('brokenConnections')]
    public function test_a_server_that_does_not_serve_commands_is_critical(array $answers)
    {
        $server = new ScriptedServer(...$answers);
        $target = $this->redis();

        $this->assertUnreachable('connection_failed', $target, $this->check($server->port)->run($target));
    }

    /**
     * @return array<string, array{list<string>}>
     */
    public static function brokenConnections(): array
    {
        return [
            'lost on the first command' => [[ScriptedServer::CLOSE]],
            'lost on the second command' => [[self::PONG, ScriptedServer::CLOSE]],
            'password required' => [["-NOAUTH Authentication required.\r\n"]],
            'still loading' => [["-LOADING Redis is loading the dataset in memory\r\n"]],
        ];
    }

    /**
     * @param  array<string, mixed>  $settings
     */
    #[DataProvider('invalidAnswers')]
    public function test_an_invalid_answer_fails_the_check(string $answer, array $settings = [])
    {
        $server = new ScriptedServer($answer);

        $this->assertFails(
            CheckFailureReason::InvalidData,
            $this->check($server->port, $settings),
            $this->redis(),
        );
    }

    /**
     * @return array<string, array{0: string, 1?: array<string, mixed>}>
     */
    public static function invalidAnswers(): array
    {
        return [
            'another protocol' => ["HTTP/1.1 400 Bad Request\r\n\r\n"],
            'another protocol, on the password' => ["HTTP/1.1 400 Bad Request\r\n\r\n", ['password' => 'secret-password']],
            'another text' => ["$5\r\nhello\r\n"],
            'any simple string' => ["+OK\r\n"],
            'number' => [":5\r\n"],
            'error' => ["-ERR unknown command\r\n"],
        ];
    }

    #[DataProvider('missingMemory')]
    public function test_memory_that_is_not_reported_stays_empty(string $answer, MetricUnavailableReason $reason)
    {
        $server = new ScriptedServer(self::PONG, $answer);
        $target = $this->redis();

        $result = $this->check($server->port)->run($target);
        [$responseTime, $memory] = $target->metricsFrom($result);

        $this->assertTrue($responseTime->isAvailable());
        $this->assertUnavailable($reason, $memory);
        $this->assertStatus(MonitoringStatus::Healthy, $target, $result);
    }

    /**
     * @return array<string, array{string, MetricUnavailableReason}>
     */
    public static function missingMemory(): array
    {
        return [
            'not permitted' => ["-NOPERM this user has no permissions\r\n", MetricUnavailableReason::Failed],
            'error' => ["-ERR unknown command\r\n", MetricUnavailableReason::Failed],
            'empty' => [self::bulk(''), MetricUnavailableReason::Failed],
            'not a number' => [self::bulk("used_memory:abc\r\n"), MetricUnavailableReason::Failed],
            'negative' => [self::bulk("used_memory:-1\r\n"), MetricUnavailableReason::Failed],
            'not in the answer' => [self::bulk("maxmemory:0\r\n"), MetricUnavailableReason::NotSupported],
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
            $this->check(ScriptedServer::closedPort()),
            $this->target('redis', $options),
        );
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function misconfigurations(): array
    {
        return [
            'no options' => [[]],
            'unknown connection' => [['connection' => 'missing', 'connect_timeout' => 1, 'read_timeout' => 1]],
            'no read timeout' => [['connection' => 'default', 'connect_timeout' => 1]],
            'unlimited connect timeout' => [['connection' => 'default', 'connect_timeout' => 0, 'read_timeout' => 1]],
        ];
    }

    /**
     * @param  array<string, mixed>  $settings
     */
    private function check(int $port, array $settings = [], ?PhpRedisConnector $connector = null): RedisCheck
    {
        return new RedisCheck(new Repository(['database' => ['redis' => ['default' => [
            'host' => '127.0.0.1',
            'port' => $port,
            'database' => '0',
            ...$settings,
        ]]]]), $connector ?? new PhpRedisConnector);
    }

    private function redis(int|float $readTimeout = 1): Target
    {
        return $this->target('redis', [
            'connection' => 'default',
            'connect_timeout' => 1,
            'read_timeout' => $readTimeout,
        ]);
    }

    private static function bulk(string $text): string
    {
        return '$'.strlen($text)."\r\n{$text}\r\n";
    }
}
