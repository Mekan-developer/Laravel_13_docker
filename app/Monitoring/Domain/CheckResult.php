<?php

declare(strict_types=1);

namespace App\Monitoring\Domain;

use InvalidArgumentException;

final readonly class CheckResult
{
    /** @var array<string, Condition> */
    public array $conditions;

    /** @var array<string, Metric> */
    public array $metrics;

    /**
     * @param  list<Condition>  $conditions
     * @param  list<Metric>  $metrics
     */
    public function __construct(
        array $conditions,
        array $metrics = [],
        public int|float|null $responseTimeMs = null,
    ) {
        if ($responseTimeMs !== null && ($responseTimeMs < 0 || ! is_finite((float) $responseTimeMs))) {
            throw new InvalidArgumentException('The response time must be a finite, non-negative number.');
        }

        $this->conditions = self::keyed($conditions, 'condition');
        $this->metrics = self::keyed($metrics, 'metric');
    }

    /**
     * @template T of Condition|Metric
     *
     * @param  list<T>  $items
     * @return array<string, T>
     */
    private static function keyed(array $items, string $kind): array
    {
        $keyed = [];

        foreach ($items as $item) {
            if (isset($keyed[$item->key])) {
                throw new InvalidArgumentException("A check result reports the {$kind} [{$item->key}] more than once.");
            }

            $keyed[$item->key] = $item;
        }

        return $keyed;
    }
}
