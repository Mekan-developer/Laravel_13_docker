<?php

declare(strict_types=1);

namespace App\Monitoring\Services;

use App\Monitoring\Domain\CheckResult;
use App\Monitoring\Domain\Condition;
use App\Monitoring\Domain\ConditionOutcome;
use App\Monitoring\Domain\Metric;
use App\Monitoring\Domain\MetricType;
use App\Monitoring\Domain\MetricUnavailableReason;
use App\Monitoring\Domain\TimestampDisplay;
use App\Monitoring\Domain\UsageUnit;
use BackedEnum;
use DateTimeImmutable;
use DateTimeInterface;
use InvalidArgumentException;
use JsonException;

/**
 * Turns check results into JSON and back. Reading is strict and builds every
 * value through its constructor, so that nothing a check could not have
 * reported itself gets in. The errors never quote the data.
 */
final class ResultSerializer
{
    private const MAX_DEPTH = 8;

    /**
     * @throws InvalidArgumentException
     */
    public function encode(CheckResult $result): string
    {
        $data = [
            'response_time_ms' => $result->responseTimeMs,
            'conditions' => array_map(fn (Condition $condition) => [
                'key' => $condition->key,
                'outcome' => $condition->outcome->value,
                'params' => $condition->params,
            ], array_values($result->conditions)),
            'metrics' => array_map(fn (Metric $metric) => $metric->type === null
                ? ['key' => $metric->key, 'unavailable' => $metric->unavailableReason?->value]
                : ['key' => $metric->key, 'type' => $metric->type->value, 'data' => $metric->data],
                array_values($result->metrics)),
        ];

        // PostgreSQL cannot store this character in JSON.
        array_walk_recursive($data, function (mixed $value, int|string $key): void {
            if (str_contains((string) $key, "\0") || (is_string($value) && str_contains($value, "\0"))) {
                throw $this->invalid('contains a null byte');
            }
        });

        try {
            return json_encode($data, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION, self::MAX_DEPTH);
        } catch (JsonException) {
            throw $this->invalid('cannot be written as JSON');
        }
    }

    /**
     * @throws InvalidArgumentException
     */
    public function decode(string $json): CheckResult
    {
        try {
            $data = json_decode($json, true, self::MAX_DEPTH, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw $this->invalid('is not valid JSON');
        }

        $data = $this->fields($data, ['response_time_ms', 'conditions', 'metrics']);

        return new CheckResult(
            array_map($this->condition(...), $this->items($data['conditions'])),
            array_map($this->metric(...), $this->items($data['metrics'])),
            $data['response_time_ms'] === null ? null : $this->number($data['response_time_ms']),
        );
    }

    private function condition(mixed $data): Condition
    {
        $data = $this->fields($data, ['key', 'outcome', 'params']);

        if (! is_array($data['params'])) {
            throw $this->invalid('has invalid condition parameters');
        }

        foreach ($data['params'] as $value) {
            if ($value !== null && ! is_scalar($value)) {
                throw $this->invalid('has invalid condition parameters');
            }
        }

        return new Condition(
            $this->text($data['key']),
            $this->enum(ConditionOutcome::class, $data['outcome']),
            $data['params'],
        );
    }

    private function metric(mixed $data): Metric
    {
        if (is_array($data) && array_key_exists('unavailable', $data)) {
            $data = $this->fields($data, ['key', 'unavailable']);

            return Metric::unavailable(
                $this->text($data['key']),
                $this->enum(MetricUnavailableReason::class, $data['unavailable']),
            );
        }

        $metric = $this->fields($data, ['key', 'type', 'data']);
        $key = $this->text($metric['key']);
        $type = $this->enum(MetricType::class, $metric['type']);

        $data = $this->fields($metric['data'], match ($type) {
            MetricType::Duration => ['ms'],
            MetricType::Usage => ['used', 'limit', 'unit'],
            MetricType::Timestamp => ['at', 'display'],
            default => ['value'],
        });

        return match ($type) {
            MetricType::Number => Metric::number($key, $this->number($data['value'])),
            MetricType::Percent => Metric::percent($key, $this->number($data['value'])),
            MetricType::Duration => Metric::duration($key, $this->number($data['ms'])),
            MetricType::Bytes => Metric::bytes($key, $this->integer($data['value'])),
            MetricType::Usage => Metric::usage(
                $key,
                $this->number($data['used']),
                $this->number($data['limit']),
                $this->enum(UsageUnit::class, $data['unit']),
            ),
            MetricType::Timestamp => Metric::timestamp(
                $key,
                $this->time($data['at']),
                $this->enum(TimestampDisplay::class, $data['display']),
            ),
            MetricType::Text => Metric::text($key, $this->text($data['value'])),
        };
    }

    /**
     * Exactly the given fields, no more and no less.
     *
     * @param  list<string>  $names
     * @return array<string, mixed>
     */
    private function fields(mixed $data, array $names): array
    {
        if (! is_array($data) || count($data) !== count($names) || array_diff_key(array_flip($names), $data) !== []) {
            throw $this->invalid('has missing or unknown fields');
        }

        return $data;
    }

    /**
     * @return list<mixed>
     */
    private function items(mixed $data): array
    {
        return is_array($data) && array_is_list($data) ? $data : throw $this->invalid('has an invalid list');
    }

    private function text(mixed $value): string
    {
        return is_string($value) ? $value : throw $this->invalid('has an invalid text');
    }

    private function number(mixed $value): int|float
    {
        return is_int($value) || is_float($value) ? $value : throw $this->invalid('has an invalid number');
    }

    private function integer(mixed $value): int
    {
        return is_int($value) ? $value : throw $this->invalid('has an invalid integer');
    }

    private function time(mixed $value): DateTimeImmutable
    {
        $time = is_string($value) ? DateTimeImmutable::createFromFormat(DateTimeInterface::ATOM, $value) : false;

        // PHP turns an impossible date such as February 30th into another one.
        return $time !== false && $time->format(DateTimeInterface::ATOM) === $value
            ? $time
            : throw $this->invalid('has an invalid time');
    }

    /**
     * @template T of BackedEnum
     *
     * @param  class-string<T>  $enum
     * @return T
     */
    private function enum(string $enum, mixed $value): BackedEnum
    {
        return (is_string($value) ? $enum::tryFrom($value) : null) ?? throw $this->invalid('has an unsupported value');
    }

    private function invalid(string $problem): InvalidArgumentException
    {
        return new InvalidArgumentException("The check result {$problem}.");
    }
}
