<?php

declare(strict_types=1);

namespace App\Monitoring\Services;

use App\Monitoring\Domain\Check;
use App\Monitoring\Domain\GroupDisplay;
use App\Monitoring\Domain\MetricDefinition;
use App\Monitoring\Domain\MetricType;
use App\Monitoring\Domain\Target;
use App\Monitoring\Domain\TargetGroup;
use App\Monitoring\Domain\Threshold;
use BackedEnum;
use InvalidArgumentException;

/**
 * Turns config/monitoring.php into targets and groups. Mistakes in the
 * configuration are reported instead of being skipped, because a target that
 * silently disappears looks the same as a healthy one.
 */
final readonly class TargetRegistry
{
    private const TARGET_KEYS = [
        'name', 'type', 'icon', 'group', 'required', 'check', 'interval',
        'required_conditions', 'thresholds', 'metrics', 'primary_metric', 'options',
    ];

    private const THRESHOLD_KEYS = ['warning', 'critical'];

    /** @var array<string, TargetGroup> */
    public array $groups;

    /** @var array<string, Target> */
    public array $targets;

    /**
     * @param  array<string, mixed>  $config
     */
    public function __construct(array $config)
    {
        $defaults = self::settings('monitoring.defaults', $config['defaults'] ?? [], self::TARGET_KEYS);
        $groups = [];
        $targets = [];

        foreach ($config['groups'] ?? [] as $key => $group) {
            $path = "monitoring.groups.{$key}";
            $group = self::settings($path, $group, ['label', 'display'], ['label', 'display']);

            $groups[$key] = new TargetGroup(
                $key,
                self::label($path, $group),
                self::enum("{$path}.display", GroupDisplay::class, $group['display']),
            );
        }

        foreach ($config['targets'] ?? [] as $id => $target) {
            $target = self::settings("monitoring.targets.{$id}", $target, self::TARGET_KEYS);
            $targets[$id] = $this->target((string) $id, [...$defaults, ...$target], $groups);
        }

        $this->groups = $groups;
        $this->targets = $targets;
    }

    public function find(string $id): ?Target
    {
        return $this->targets[$id] ?? null;
    }

    /**
     * @param  array<string, mixed>  $config
     * @param  array<string, TargetGroup>  $groups
     */
    private function target(string $id, array $config, array $groups): Target
    {
        $path = "monitoring.targets.{$id}";
        $config = self::settings($path, $config, self::TARGET_KEYS, ['name', 'type', 'icon', 'group', 'interval']);

        if (! isset($groups[$config['group']])) {
            throw new InvalidArgumentException("The target [{$id}] uses the unknown group [{$config['group']}].");
        }

        $check = $config['check'] ?? null;

        if ($check !== null && ! (is_string($check) && is_subclass_of($check, Check::class))) {
            throw new InvalidArgumentException("The check of target [{$id}] must be the name of a class implementing ".Check::class.'.');
        }

        $metrics = [];

        foreach ($config['metrics'] ?? [] as $key => $metric) {
            $metricPath = "{$path}.metrics.{$key}";
            $metric = self::settings($metricPath, $metric, ['label', 'type'], ['label', 'type']);

            $metrics[] = new MetricDefinition(
                (string) $key,
                self::label($metricPath, $metric),
                self::enum("{$metricPath}.type", MetricType::class, $metric['type']),
            );
        }

        $thresholds = [];

        foreach ($config['thresholds'] ?? [] as $key => $limits) {
            $thresholds[$key] = new Threshold(
                ...self::settings("{$path}.thresholds.{$key}", $limits, self::THRESHOLD_KEYS),
            );
        }

        return new Target(
            id: $id,
            name: $config['name'],
            type: $config['type'],
            icon: $config['icon'],
            group: $config['group'],
            required: $config['required'] ?? true,
            check: $check,
            intervalSeconds: $config['interval'],
            requiredConditions: $config['required_conditions'] ?? [],
            thresholds: $thresholds,
            metrics: $metrics,
            primaryMetric: $config['primary_metric'] ?? null,
            options: $config['options'] ?? [],
        );
    }

    /**
     * @param  string  $path  Where the settings are, to name it in the error.
     * @param  list<string>  $known
     * @param  list<string>  $required
     * @return array<string, mixed>
     */
    private static function settings(string $path, mixed $settings, array $known, array $required = []): array
    {
        if (! is_array($settings)) {
            throw new InvalidArgumentException("The setting [{$path}] must be an array.");
        }

        $unknown = array_diff(array_keys($settings), $known);

        if ($unknown !== []) {
            throw new InvalidArgumentException("The setting [{$path}] has unknown settings: ".implode(', ', $unknown).'.');
        }

        foreach ($required as $key) {
            if (! isset($settings[$key])) {
                throw new InvalidArgumentException("The setting [{$path}] has no [{$key}].");
            }
        }

        return $settings;
    }

    /**
     * @param  array<string, mixed>  $settings
     */
    private static function label(string $path, array $settings): string
    {
        $label = $settings['label'];

        if (! is_string($label) || trim($label) === '') {
            throw new InvalidArgumentException("The setting [{$path}.label] must be a text that is not empty.");
        }

        return $label;
    }

    /**
     * @template T of BackedEnum
     *
     * @param  class-string<T>  $enum
     * @return T
     */
    private static function enum(string $path, string $enum, mixed $value): BackedEnum
    {
        return (is_string($value) ? $enum::tryFrom($value) : null) ?? throw new InvalidArgumentException(
            "The setting [{$path}] must be one of: ".implode(', ', array_column($enum::cases(), 'value')).'.',
        );
    }
}
