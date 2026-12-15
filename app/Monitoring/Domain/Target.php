<?php

declare(strict_types=1);

namespace App\Monitoring\Domain;

use InvalidArgumentException;

/**
 * Identity and configuration of something that is monitored. It holds no
 * observed state.
 */
final readonly class Target
{
    public ConfigurationState $configuration;

    /**
     * @param  class-string<Check>|null  $check  Null when the target is declared but not configured.
     * @param  list<string>  $requiredConditions  Conditions a result must evaluate before the target can be healthy.
     * @param  array<string, Threshold>  $thresholds
     * @param  list<MetricDefinition>  $metrics
     * @param  array<string, mixed>  $options  Settings of the check, such as addresses. Never send them to the browser.
     */
    public function __construct(
        public string $id,
        public string $name,
        public string $type,
        public string $icon,
        public string $group,
        public bool $required,
        public ?string $check,
        public int $intervalSeconds,
        public array $requiredConditions = [],
        public array $thresholds = [],
        public array $metrics = [],
        public ?string $primaryMetric = null,
        public array $options = [],
    ) {
        if (preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $id) !== 1) {
            throw new InvalidArgumentException("The target id [{$id}] must be a lowercase slug.");
        }

        if ($intervalSeconds < 1) {
            throw new InvalidArgumentException("The interval of target [{$id}] must be at least one second.");
        }

        if ($check !== null && $requiredConditions === []) {
            throw new InvalidArgumentException("The configured target [{$id}] needs at least one required condition.");
        }

        if ($primaryMetric !== null && ! in_array($primaryMetric, array_column($metrics, 'key'), true)) {
            throw new InvalidArgumentException("The primary metric [{$primaryMetric}] of target [{$id}] is not defined.");
        }

        $this->configuration = $check === null
            ? ConfigurationState::NotConfigured
            : ConfigurationState::Configured;
    }

    /**
     * One metric per definition, in the configured order. A metric the result
     * does not contain is unavailable, and so is one of an unexpected type.
     *
     * @return list<Metric>
     */
    public function metricsFrom(?CheckResult $result): array
    {
        return array_map(function (MetricDefinition $definition) use ($result): Metric {
            $metric = $result->metrics[$definition->key] ?? null;

            if ($metric === null) {
                return Metric::unavailable($definition->key, MetricUnavailableReason::NotCollected);
            }

            if ($metric->isAvailable() && $metric->type !== $definition->type) {
                return Metric::unavailable($definition->key, MetricUnavailableReason::Failed);
            }

            return $metric;
        }, $this->metrics);
    }
}
