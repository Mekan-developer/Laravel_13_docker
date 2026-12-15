<?php

namespace Tests\Unit\Monitoring;

use App\Monitoring\Domain\CheckResult;
use App\Monitoring\Domain\Condition;
use App\Monitoring\Domain\ConditionOutcome;
use App\Monitoring\Domain\Metric;
use App\Monitoring\Domain\MetricDefinition;
use App\Monitoring\Domain\MetricType;
use App\Monitoring\Domain\MetricUnavailableReason;
use App\Monitoring\Domain\Target;
use App\Monitoring\Domain\TimestampDisplay;
use App\Monitoring\Domain\UsageUnit;
use Closure;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class CheckResultTest extends TestCase
{
    #[DataProvider('invalidValues')]
    public function test_invalid_values_are_rejected(Closure $create)
    {
        $this->expectException(InvalidArgumentException::class);

        $create();
    }

    /**
     * @return array<string, array{Closure}>
     */
    public static function invalidValues(): array
    {
        $ok = fn (string $key) => new Condition($key, ConditionOutcome::Ok);

        return [
            'duplicate condition' => [fn () => new CheckResult([$ok('slow'), $ok('slow')])],
            'duplicate metric' => [fn () => new CheckResult([], [Metric::number('jobs', 1), Metric::number('jobs', 2)])],
            'negative response time' => [fn () => new CheckResult([], [], -1)],
            'infinite response time' => [fn () => new CheckResult([], [], INF)],
            'condition without a key' => [fn () => $ok('')],
            'metric without a key' => [fn () => Metric::number('', 1)],
            'not a number' => [fn () => Metric::number('jobs', NAN)],
            'negative percentage' => [fn () => Metric::percent('load', -1)],
            'negative duration' => [fn () => Metric::duration('response_time', -0.1)],
            'negative size' => [fn () => Metric::bytes('size', -1)],
            'negative usage' => [fn () => Metric::usage('connections', -1, 100, UsageUnit::Count)],
            'usage without a limit' => [fn () => Metric::usage('connections', 1, 0, UsageUnit::Count)],
            'empty text' => [fn () => Metric::text('version', '')],
        ];
    }

    public function test_metric_data_matches_the_typescript_contract()
    {
        $at = new DateTimeImmutable('2026-01-15T12:00:00+00:00');

        $this->assertSame(['value' => 3], Metric::number('jobs', 3)->data);
        $this->assertSame(['value' => 42.5], Metric::percent('load', 42.5)->data);
        $this->assertSame(['ms' => 12], Metric::duration('response_time', 12)->data);
        $this->assertSame(['value' => 2048], Metric::bytes('size', 2048)->data);
        $this->assertSame(
            ['used' => 6, 'limit' => 100, 'unit' => 'count'],
            Metric::usage('connections', 6, 100, UsageUnit::Count)->data,
        );
        $this->assertSame(
            ['at' => '2026-01-15T12:00:00+00:00', 'display' => 'since'],
            Metric::timestamp('last_heartbeat', $at, TimestampDisplay::Since)->data,
        );
        $this->assertSame(['value' => '17.2'], Metric::text('version', '17.2')->data);
    }

    public function test_a_measured_zero_is_available()
    {
        $metric = Metric::number('jobs', 0);

        $this->assertTrue($metric->isAvailable());
        $this->assertSame(['value' => 0], $metric->data);
    }

    public function test_an_unavailable_metric_has_no_value()
    {
        $metric = Metric::unavailable('jobs', MetricUnavailableReason::Failed);

        $this->assertFalse($metric->isAvailable());
        $this->assertNull($metric->data);
        $this->assertSame(MetricUnavailableReason::Failed, $metric->unavailableReason);
    }

    public function test_a_target_lists_its_metrics_in_order_and_marks_the_missing_ones()
    {
        $metrics = $this->target()->metricsFrom(new CheckResult([], [
            Metric::bytes('size', 2048),
            Metric::number('not_defined', 1),
            Metric::number('response_time', 12),
        ]));

        $this->assertSame(['response_time', 'jobs', 'size'], array_column($metrics, 'key'));

        // Reported as a number, but defined as a duration.
        $this->assertSame(MetricUnavailableReason::Failed, $metrics[0]->unavailableReason);
        $this->assertSame(MetricUnavailableReason::NotCollected, $metrics[1]->unavailableReason);
        $this->assertNull($metrics[1]->data);
        $this->assertSame(['value' => 2048], $metrics[2]->data);
    }

    public function test_a_target_without_a_result_has_no_metric_values()
    {
        $metrics = $this->target()->metricsFrom(null);

        $this->assertCount(3, $metrics);

        foreach ($metrics as $metric) {
            $this->assertSame(MetricUnavailableReason::NotCollected, $metric->unavailableReason);
        }
    }

    public function test_the_reason_given_by_the_check_is_kept()
    {
        $result = new CheckResult([], [Metric::unavailable('jobs', MetricUnavailableReason::NotSupported)]);

        $this->assertSame(
            MetricUnavailableReason::NotSupported,
            $this->target()->metricsFrom($result)[1]->unavailableReason,
        );
    }

    private function target(): Target
    {
        return new Target(
            id: 'example',
            name: 'Example',
            type: 'Service',
            icon: 'server',
            group: 'services',
            required: true,
            check: FakeCheck::class,
            intervalSeconds: 60,
            requiredConditions: ['unreachable'],
            metrics: [
                new MetricDefinition('response_time', 'Response time', MetricType::Duration),
                new MetricDefinition('jobs', 'Jobs', MetricType::Number),
                new MetricDefinition('size', 'Size', MetricType::Bytes),
            ],
        );
    }
}
