<?php

namespace Tests\Unit\Monitoring;

use App\Monitoring\Domain\CheckResult;
use App\Monitoring\Domain\Condition;
use App\Monitoring\Domain\ConditionOutcome;
use App\Monitoring\Domain\Metric;
use App\Monitoring\Domain\MetricUnavailableReason;
use App\Monitoring\Domain\TimestampDisplay;
use App\Monitoring\Domain\UsageUnit;
use App\Monitoring\Services\ResultSerializer;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ResultSerializerTest extends TestCase
{
    public function test_every_kind_of_value_survives()
    {
        $result = self::everyKindOfValue();
        $serializer = new ResultSerializer;

        $restored = $serializer->decode($serializer->encode($result));

        $this->assertEquals($result, $restored);
        $this->assertSame(12.0, $restored->responseTimeMs);
        $this->assertSame(0, $restored->metrics['number']->data['value'] ?? null);
        $this->assertSame(50.0, $restored->metrics['percent']->data['value'] ?? null);
    }

    public function test_a_result_without_metrics_survives()
    {
        $serializer = new ResultSerializer;
        $result = new CheckResult([]);

        $this->assertSame('{"response_time_ms":null,"conditions":[],"metrics":[]}', $serializer->encode($result));
        $this->assertEquals($result, $serializer->decode($serializer->encode($result)));
    }

    #[DataProvider('unwritableTexts')]
    public function test_text_that_cannot_be_stored_is_rejected_without_quoting_it(string $text)
    {
        try {
            (new ResultSerializer)->encode(new CheckResult([], [Metric::text('version', $text)]));
        } catch (InvalidArgumentException $e) {
            $this->assertStringNotContainsString('secret', $e->getMessage());
            $this->assertNull($e->getPrevious());

            return;
        }

        $this->fail('The text was accepted.');
    }

    /**
     * @return array<string, array{string}>
     */
    public static function unwritableTexts(): array
    {
        return [
            'null byte' => ["secret\0"],
            'invalid encoding' => ["secret\xff"],
        ];
    }

    #[DataProvider('invalidDocuments')]
    public function test_anything_else_is_rejected_without_quoting_it(string $json)
    {
        try {
            (new ResultSerializer)->decode($json);
        } catch (InvalidArgumentException $e) {
            $this->assertStringNotContainsString('secret', $e->getMessage());

            return;
        }

        $this->fail('The document was accepted.');
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidDocuments(): array
    {
        $metric = fn (string $metric): array => ['{"response_time_ms":null,"conditions":[],"metrics":['.$metric.']}'];
        $condition = fn (string $condition): array => ['{"response_time_ms":null,"conditions":['.$condition.'],"metrics":[]}'];

        return [
            'empty' => [''],
            'not json' => ['secret'],
            'serialized php' => ['O:8:"stdClass":0:{}'],
            'null' => ['null'],
            'a list' => ['[1,2,3]'],
            'missing field' => ['{"response_time_ms":null,"conditions":[]}'],
            'unknown field' => ['{"response_time_ms":null,"conditions":[],"metrics":[],"secret":1}'],
            'conditions by key' => ['{"response_time_ms":null,"conditions":{"a":1},"metrics":[]}'],
            'response time as text' => ['{"response_time_ms":"1","conditions":[],"metrics":[]}'],
            'negative response time' => ['{"response_time_ms":-1,"conditions":[],"metrics":[]}'],
            'too deep' => [str_repeat('[', 20).str_repeat(']', 20)],
            'unknown outcome' => $condition('{"key":"a","outcome":"secret","params":{}}'),
            'condition without a key' => $condition('{"key":"","outcome":"ok","params":{}}'),
            'nested parameter' => $condition('{"key":"a","outcome":"ok","params":{"a":["secret"]}}'),
            'condition twice' => $condition('{"key":"a","outcome":"ok","params":{}},{"key":"a","outcome":"ok","params":{}}'),
            'unknown metric type' => $metric('{"key":"a","type":"secret","data":{"value":1}}'),
            'wrong field for the type' => $metric('{"key":"a","type":"duration","data":{"value":1}}'),
            'bytes as a fraction' => $metric('{"key":"a","type":"bytes","data":{"value":1.5}}'),
            'number as text' => $metric('{"key":"a","type":"number","data":{"value":"1"}}'),
            'usage without a limit' => $metric('{"key":"a","type":"usage","data":{"used":1,"limit":0,"unit":"count"}}'),
            'impossible date' => $metric('{"key":"a","type":"timestamp","data":{"at":"2026-02-30T00:00:00+00:00","display":"since"}}'),
            'relative date' => $metric('{"key":"a","type":"timestamp","data":{"at":"now","display":"since"}}'),
            'unknown reason' => $metric('{"key":"a","unavailable":"secret"}'),
            'available and unavailable' => $metric('{"key":"a","type":"number","data":{"value":1},"unavailable":"failed"}'),
        ];
    }

    /**
     * A result with every kind of condition parameter and metric.
     */
    public static function everyKindOfValue(): CheckResult
    {
        return new CheckResult([
            new Condition('unreachable', ConditionOutcome::Ok),
            new Condition('unexpected_status', ConditionOutcome::Critical, [
                'status' => 503, 'ratio' => 0.5, 'retry' => false, 'reason' => 'timeout', 'since' => null,
            ]),
        ], [
            Metric::number('number', 0),
            Metric::percent('percent', 50.0),
            Metric::duration('duration', 1.25),
            Metric::bytes('bytes', PHP_INT_MAX),
            Metric::usage('usage', 3, 100, UsageUnit::Count),
            Metric::timestamp('timestamp', new DateTimeImmutable('2026-01-15T12:00:00+05:00'), TimestampDisplay::Since),
            Metric::text('text', 'Größe "1/2" \u0000 данные'),
            Metric::unavailable('unavailable', MetricUnavailableReason::NotSupported),
        ], 12.0);
    }
}
