<?php

declare(strict_types=1);

namespace App\Monitoring\Checks;

use App\Monitoring\Domain\CheckFailed;
use App\Monitoring\Domain\CheckFailureReason;
use App\Monitoring\Domain\CheckResult;
use App\Monitoring\Domain\Metric;
use App\Monitoring\Domain\MetricUnavailableReason;
use App\Monitoring\Domain\Target;
use App\Monitoring\Domain\UsageUnit;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Support\Arr;
use Illuminate\Support\ConfigurationUrlParser;
use PDO;
use PDOException;

/**
 * Options:
 *   connection       Name of a "pgsql" connection in config/database.php.
 *   connect_timeout  Seconds. PostgreSQL's client rounds one second up to two.
 *   query_timeout    Seconds per query, enforced by the server.
 *
 * It opens a connection of its own, so that the limits do not affect the
 * application and a connection that is already open cannot hide a problem.
 */
final class PostgresCheck extends InfrastructureCheck
{
    private const CONNECTION_SETTINGS = [
        'host', 'port', 'database', 'username', 'password', 'charset', 'connect_via_database', 'connect_via_port',
        'sslmode', 'sslcert', 'sslkey', 'sslrootcert',
    ];

    private const STATISTICS = <<<'SQL'
        select
            (select sum(numbackends) from pg_stat_database)::int as connections,
            current_setting('max_connections')::int as max_connections,
            pg_database_size(current_database()) as database_size
        SQL;

    public function __construct(
        private readonly Repository $config,
        private readonly SingleAttemptPostgresConnector $connector,
    ) {}

    protected function observe(Target $target): CheckResult
    {
        $settings = $this->settings($target);

        try {
            $pdo = $this->connector->connect($settings);
        } catch (PDOException $e) {
            return $this->unreachable($target, str_contains($e->getMessage(), 'timeout expired')
                ? UnreachableReason::Timeout
                : UnreachableReason::ConnectionFailed);
        }

        $startedAt = hrtime(true);

        try {
            $answer = $this->row($pdo, 'select 1 as alive');
        } catch (PDOException $e) {
            return $this->unreachable($target, $this->reason($e) ?? UnreachableReason::ConnectionFailed);
        }

        $responseTime = $this->millisecondsSince($startedAt);

        if (($answer['alive'] ?? null) !== 1) {
            throw new CheckFailed(CheckFailureReason::InvalidData);
        }

        try {
            $statistics = $this->row($pdo, self::STATISTICS);
        } catch (PDOException $e) {
            if (($reason = $this->reason($e)) !== null) {
                return $this->unreachable($target, $reason);
            }

            // The server works, it only refuses this query.
            $statistics = [];
        }

        return new CheckResult([$this->reachable()], [
            Metric::duration('response_time', $responseTime),
            $this->connections($statistics),
            $this->databaseSize($statistics),
        ], $responseTime);
    }

    /**
     * @return array<string, mixed>
     */
    private function settings(Target $target): array
    {
        $settings = $this->config->get('database.connections.'.($target->options['connection'] ?? ''));

        if (! is_array($settings) || ($settings['driver'] ?? null) !== 'pgsql') {
            throw new CheckFailed(CheckFailureReason::InternalError);
        }

        return [
            ...Arr::only((new ConfigurationUrlParser)->parseConfiguration($settings), self::CONNECTION_SETTINGS),
            'options' => [PDO::ATTR_TIMEOUT => (int) ceil($this->seconds($target, 'connect_timeout'))],
            'server_options' => ['statement_timeout' => (int) ceil($this->seconds($target, 'query_timeout') * 1000)],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function row(PDO $pdo, string $sql): array
    {
        $statement = $pdo->query($sql);
        $row = $statement === false ? false : $statement->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : [];
    }

    /**
     * Null when the server answered with an error that concerns only the query.
     */
    private function reason(PDOException $e): ?UnreachableReason
    {
        $state = (string) $e->getCode();

        return match (true) {
            // Canceled because of statement_timeout.
            $state === '57014' => UnreachableReason::Timeout,
            // Connection errors, a server that is shutting down, a connection that was lost.
            str_starts_with($state, '08'), str_starts_with($state, '57P'), $state === 'HY000' => UnreachableReason::ConnectionFailed,
            default => null,
        };
    }

    /**
     * @param  array<string, mixed>  $statistics
     */
    private function connections(array $statistics): Metric
    {
        $used = $statistics['connections'] ?? null;
        $limit = $statistics['max_connections'] ?? null;

        return is_int($used) && $used >= 0 && is_int($limit) && $limit > 0
            ? Metric::usage('connections', $used, $limit, UsageUnit::Count)
            : Metric::unavailable('connections', MetricUnavailableReason::Failed);
    }

    /**
     * @param  array<string, mixed>  $statistics
     */
    private function databaseSize(array $statistics): Metric
    {
        $size = $statistics['database_size'] ?? null;

        return is_int($size) && $size >= 0
            ? Metric::bytes('database_size', $size)
            : Metric::unavailable('database_size', MetricUnavailableReason::Failed);
    }
}
