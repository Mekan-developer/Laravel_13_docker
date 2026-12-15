<?php

declare(strict_types=1);

namespace App\Monitoring\Checks;

use App\Monitoring\Domain\CheckFailed;
use App\Monitoring\Domain\CheckFailureReason;
use App\Monitoring\Domain\CheckResult;
use App\Monitoring\Domain\Metric;
use App\Monitoring\Domain\MetricUnavailableReason;
use App\Monitoring\Domain\Target;
use ErrorException;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Redis\Connectors\PhpRedisConnector;
use Illuminate\Support\Arr;
use Illuminate\Support\ConfigurationUrlParser;
use Redis;
use RedisException;

/**
 * Options:
 *   connection       Name of a connection in the "redis" section of config/database.php.
 *   connect_timeout  Seconds.
 *   read_timeout     Seconds per command.
 *
 * Commands are sent through the phpredis client itself. Laravel's connection
 * repeats PING after a timeout, which doubles the time limit.
 */
final class RedisCheck extends InfrastructureCheck
{
    private const CONNECTION_SETTINGS = ['scheme', 'host', 'port', 'username', 'password', 'context'];

    /** Redis returns it unchanged, so any other answer is recognized as invalid. */
    private const PING = 'monitoring';

    public function __construct(
        private readonly Repository $config,
        private readonly PhpRedisConnector $connector,
    ) {}

    protected function observe(Target $target): CheckResult
    {
        $settings = $this->settings($target);
        $startedAt = hrtime(true);

        try {
            /** @var Redis $client */
            $client = $this->connector->connect($settings, [])->client();
        } catch (RedisException|ErrorException $e) {
            $this->rejectMalformed($e);

            // An unknown host name also causes a PHP warning, which Laravel turns
            // into an exception. Looking the name up may take longer than the limit.
            if ($e instanceof ErrorException || $e->getPrevious() instanceof ErrorException) {
                return $this->unreachable($target, UnreachableReason::ConnectionFailed);
            }

            // The password is sent here as well, so either limit may apply.
            return $this->unreachable(
                $target,
                $this->reason($startedAt, min($settings['timeout'], $settings['read_timeout'])),
            );
        }

        $startedAt = hrtime(true);

        try {
            $answer = $client->ping(self::PING);
        } catch (RedisException|ErrorException $e) {
            $this->rejectMalformed($e);

            return $this->unreachable($target, $this->reason($startedAt, $settings['read_timeout']));
        }

        $responseTime = $this->millisecondsSince($startedAt);

        if ($answer !== self::PING) {
            throw new CheckFailed(CheckFailureReason::InvalidData);
        }

        $startedAt = hrtime(true);

        try {
            $memory = $client->info('memory');
        } catch (RedisException|ErrorException $e) {
            if ($e instanceof ErrorException || ! $client->isConnected()) {
                return $this->unreachable($target, $this->reason($startedAt, $settings['read_timeout']));
            }

            // Redis works, it only refuses this command.
            $memory = false;
        }

        return new CheckResult([$this->reachable()], [
            Metric::duration('response_time', $responseTime),
            $this->memoryUsed($memory),
        ], $responseTime);
    }

    /**
     * @return array<string, mixed>
     */
    private function settings(Target $target): array
    {
        $settings = $this->config->get('database.redis.'.($target->options['connection'] ?? ''));

        if (! is_array($settings)) {
            throw new CheckFailed(CheckFailureReason::InternalError);
        }

        $settings = (new ConfigurationUrlParser)->parseConfiguration($settings);

        // A URL states the scheme as the driver.
        if (in_array($settings['driver'] ?? null, ['tcp', 'tls'], true)) {
            $settings['scheme'] = $settings['driver'];
        }

        return [
            ...Arr::only($settings, self::CONNECTION_SETTINGS),
            'timeout' => $this->seconds($target, 'connect_timeout'),
            'read_timeout' => $this->seconds($target, 'read_timeout'),
            'max_retries' => 0,
            'persistent' => false,
        ];
    }

    /**
     * The client reports a timeout and a lost connection with the same message.
     */
    private function reason(int $startedAt, int|float $limit): UnreachableReason
    {
        return $this->millisecondsSince($startedAt) >= $limit * 950
            ? UnreachableReason::Timeout
            : UnreachableReason::ConnectionFailed;
    }

    private function rejectMalformed(RedisException|ErrorException $e): void
    {
        if (str_starts_with($e->getMessage(), 'protocol error')) {
            throw new CheckFailed(CheckFailureReason::InvalidData);
        }
    }

    private function memoryUsed(mixed $memory): Metric
    {
        if (! is_array($memory)) {
            return Metric::unavailable('memory_used', MetricUnavailableReason::Failed);
        }

        $used = $memory['used_memory'] ?? null;

        return match (true) {
            is_int($used) && $used >= 0 => Metric::bytes('memory_used', $used),
            $used === null => Metric::unavailable('memory_used', MetricUnavailableReason::NotSupported),
            default => Metric::unavailable('memory_used', MetricUnavailableReason::Failed),
        };
    }
}
