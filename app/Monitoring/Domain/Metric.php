<?php

declare(strict_types=1);

namespace App\Monitoring\Domain;

use DateTimeImmutable;
use DateTimeInterface;
use InvalidArgumentException;

/**
 * A measured value, or the reason why there is none. An unavailable metric has
 * no value at all, so it cannot be mistaken for zero.
 */
final readonly class Metric
{
    /**
     * @param  array<string, float|int|string>|null  $data  Shaped like the matching `MetricData` in
     *                                                      resources/js/types/monitoring.ts, without `type`.
     */
    private function __construct(
        public string $key,
        public ?MetricType $type,
        public ?array $data,
        public ?MetricUnavailableReason $unavailableReason,
    ) {
        if ($key === '') {
            throw new InvalidArgumentException('A metric key must not be empty.');
        }
    }

    public static function number(string $key, int|float $value): self
    {
        self::assertFinite($key, $value);

        return new self($key, MetricType::Number, ['value' => $value], null);
    }

    public static function percent(string $key, int|float $value): self
    {
        self::assertNotNegative($key, $value);

        return new self($key, MetricType::Percent, ['value' => $value], null);
    }

    public static function duration(string $key, int|float $milliseconds): self
    {
        self::assertNotNegative($key, $milliseconds);

        return new self($key, MetricType::Duration, ['ms' => $milliseconds], null);
    }

    public static function bytes(string $key, int $value): self
    {
        self::assertNotNegative($key, $value);

        return new self($key, MetricType::Bytes, ['value' => $value], null);
    }

    /**
     * When the limit is unknown or unlimited, report a number or bytes instead.
     */
    public static function usage(string $key, int|float $used, int|float $limit, UsageUnit $unit): self
    {
        self::assertNotNegative($key, $used);
        self::assertNotNegative($key, $limit);

        if ($limit <= 0) {
            throw new InvalidArgumentException("The limit of metric [{$key}] must be greater than zero.");
        }

        return new self($key, MetricType::Usage, ['used' => $used, 'limit' => $limit, 'unit' => $unit->value], null);
    }

    public static function timestamp(string $key, DateTimeImmutable $at, TimestampDisplay $display): self
    {
        return new self($key, MetricType::Timestamp, [
            'at' => $at->format(DateTimeInterface::ATOM),
            'display' => $display->value,
        ], null);
    }

    public static function text(string $key, string $value): self
    {
        if ($value === '') {
            throw new InvalidArgumentException("The text of metric [{$key}] must not be empty.");
        }

        return new self($key, MetricType::Text, ['value' => $value], null);
    }

    public static function unavailable(string $key, MetricUnavailableReason $reason): self
    {
        return new self($key, null, null, $reason);
    }

    public function isAvailable(): bool
    {
        return $this->data !== null;
    }

    private static function assertFinite(string $key, int|float $value): void
    {
        if (is_float($value) && ! is_finite($value)) {
            throw new InvalidArgumentException("The value of metric [{$key}] must be a finite number.");
        }
    }

    private static function assertNotNegative(string $key, int|float $value): void
    {
        self::assertFinite($key, $value);

        if ($value < 0) {
            throw new InvalidArgumentException("The value of metric [{$key}] must not be negative.");
        }
    }
}
