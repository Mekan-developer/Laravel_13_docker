<?php

namespace Tests\Unit\Monitoring;

use App\Monitoring\Domain\Check;
use App\Monitoring\Domain\CheckExecution;
use App\Monitoring\Domain\CheckFailed;
use App\Monitoring\Domain\CheckFailureReason;
use App\Monitoring\Domain\CheckResult;
use App\Monitoring\Domain\CollectorHealth;
use App\Monitoring\Domain\CollectorState;
use App\Monitoring\Domain\ConditionOutcome;
use App\Monitoring\Domain\Metric;
use App\Monitoring\Domain\MetricUnavailableReason;
use App\Monitoring\Domain\MonitoringStatus;
use App\Monitoring\Domain\StatusResolver;
use App\Monitoring\Domain\Target;
use App\Monitoring\Services\TargetRegistry;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

/**
 * Runs checks for the targets that config/monitoring.php ships, with other
 * options, and resolves the status the way the collector will.
 */
abstract class CheckTestCase extends TestCase
{
    private const NOW = '2026-01-15T12:00:00+00:00';

    private const SECRETS = ['db.internal.example', 'secret-user', 'secret-password', 'secret-database'];

    /**
     * @param  array<string, mixed>  $options
     */
    protected function target(string $id, array $options): Target
    {
        $config = require __DIR__.'/../../../config/monitoring.php';
        $config['targets'] = [$id => [...$config['targets'][$id], 'options' => $options]];

        $target = (new TargetRegistry($config))->find($id);
        $this->assertNotNull($target);

        return $target;
    }

    protected function assertStatus(MonitoringStatus $expected, Target $target, CheckResult|CheckFailed $outcome): void
    {
        $now = new DateTimeImmutable(self::NOW);

        $resolver = new StatusResolver(
            staleAfterIntervals: 3,
            collectorIntervalSeconds: 60,
            schedulerStaleAfterSeconds: 180,
        );

        $health = $resolver->resolveTarget(
            $target,
            $outcome instanceof CheckFailed
                ? CheckExecution::failed($now, $outcome->reason)
                : CheckExecution::completed($now, $outcome),
            null,
            new CollectorHealth(CollectorState::Running, null, $now),
            $now,
        );

        $this->assertSame($expected, $health->status);
    }

    /**
     * The target is critical, the reason is a fixed code and no metric has a value.
     */
    protected function assertUnreachable(string $reason, Target $target, CheckResult $result): void
    {
        $this->assertSame(['unreachable'], array_keys($result->conditions));
        $this->assertSame(ConditionOutcome::Critical, $result->conditions['unreachable']->outcome);
        $this->assertSame(['reason' => $reason], $result->conditions['unreachable']->params);
        $this->assertNull($result->responseTimeMs);
        $this->assertNotEmpty($target->metrics);

        foreach ($target->metricsFrom($result) as $metric) {
            $this->assertUnavailable(MetricUnavailableReason::Failed, $metric);
        }

        $this->assertNoSecrets((string) json_encode($result));
        $this->assertStatus(MonitoringStatus::Critical, $target, $result);
    }

    /**
     * The check states the fixed reason and nothing else, and the target is unknown.
     */
    protected function assertFails(CheckFailureReason $reason, Check $check, Target $target): void
    {
        try {
            $check->run($target);
        } catch (CheckFailed $e) {
            $this->assertSame($reason, $e->reason);
            $this->assertNull($e->getPrevious());
            $this->assertNoSecrets((string) $e);
            $this->assertStatus(MonitoringStatus::Unknown, $target, $e);

            return;
        }

        $this->fail('The check did not fail.');
    }

    protected function assertUnavailable(MetricUnavailableReason $reason, Metric $metric): void
    {
        $this->assertNull($metric->data, $metric->key);
        $this->assertSame($reason, $metric->unavailableReason, $metric->key);
    }

    protected function assertNoSecrets(string $text): void
    {
        foreach (self::SECRETS as $secret) {
            $this->assertStringNotContainsString($secret, $text);
        }
    }

    /**
     * Runs the callback and checks how many seconds it took.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    protected function assertTakes(float $atLeast, float $lessThan, callable $callback): mixed
    {
        $startedAt = hrtime(true);
        $result = $callback();
        $seconds = (hrtime(true) - $startedAt) / 1e9;

        $this->assertGreaterThanOrEqual($atLeast, $seconds);
        $this->assertLessThan($lessThan, $seconds);

        return $result;
    }
}
