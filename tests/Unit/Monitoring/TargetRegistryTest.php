<?php

namespace Tests\Unit\Monitoring;

use App\Monitoring\Domain\ConfigurationState;
use App\Monitoring\Domain\GroupDisplay;
use App\Monitoring\Domain\MetricType;
use App\Monitoring\Services\TargetRegistry;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;
use Throwable;

class TargetRegistryTest extends TestCase
{
    public function test_it_builds_groups_and_targets_from_the_configuration()
    {
        $registry = $this->registry([
            'search' => [
                'name' => 'Search',
                'type' => 'Index',
                'icon' => 'zap',
                'group' => 'services',
                'required' => false,
                'check' => FakeCheck::class,
                'interval' => 300,
                'required_conditions' => ['unreachable'],
                'thresholds' => ['response_time' => ['warning' => 200, 'critical' => 1000], 'age' => ['warning' => 60]],
                'metrics' => ['response_time' => ['label' => 'Response time', 'type' => 'duration']],
                'primary_metric' => 'response_time',
                'options' => ['url' => 'http://search.internal'],
            ],
        ]);

        $target = $registry->find('search');

        $this->assertSame(GroupDisplay::Cards, $registry->groups['services']->display);
        $this->assertNotNull($target);
        $this->assertSame('search', $target->id);
        $this->assertSame('zap', $target->icon);
        $this->assertFalse($target->required);
        $this->assertSame(ConfigurationState::Configured, $target->configuration);
        $this->assertSame(FakeCheck::class, $target->check);
        $this->assertSame(300, $target->intervalSeconds);
        $this->assertSame(['unreachable'], $target->requiredConditions);
        $this->assertSame(1000, $target->thresholds['response_time']->critical);
        $this->assertNull($target->thresholds['age']->critical);
        $this->assertSame(MetricType::Duration, $target->metrics[0]->type);
        $this->assertSame('response_time', $target->primaryMetric);
        $this->assertSame(['url' => 'http://search.internal'], $target->options);
    }

    public function test_a_target_falls_back_to_the_defaults()
    {
        $target = $this->registry(['search' => $this->minimal()])->find('search');

        $this->assertNotNull($target);
        $this->assertSame('server', $target->icon);
        $this->assertSame(60, $target->intervalSeconds);
        $this->assertTrue($target->required);
        $this->assertSame(ConfigurationState::NotConfigured, $target->configuration);
    }

    public function test_an_unknown_target_is_not_found()
    {
        $this->assertNull($this->registry([])->find('missing'));
    }

    /**
     * @param  array<string, mixed>  $settings
     */
    #[DataProvider('mistakes')]
    public function test_configuration_mistakes_are_reported(array $settings, string $message, string $id = 'search')
    {
        try {
            $this->registry([$id => [...$this->minimal(), ...$settings]]);
        } catch (Throwable $e) {
            $this->assertStringContainsString($message, $e->getMessage());

            return;
        }

        $this->fail('The mistake was not reported.');
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: string, 2?: string}>
     */
    public static function mistakes(): array
    {
        return [
            'misspelled setting' => [['requierd' => true], '[monitoring.targets.search] has unknown settings: requierd'],
            'missing name' => [['name' => null], 'has no [name]'],
            'unknown group' => [['group' => 'other'], 'unknown group [other]'],
            'not a check' => [['check' => stdClass::class], 'class implementing'],
            'missing check class' => [['check' => 'App\\Missing'], 'class implementing'],
            'configured without required conditions' => [['check' => FakeCheck::class], 'at least one required condition'],
            'zero interval' => [['interval' => 0], 'at least one second'],
            'unknown metric type' => [
                ['metrics' => ['a' => ['label' => 'A', 'type' => 'colour']]],
                '[monitoring.targets.search.metrics.a.type] must be one of: number, percent',
            ],
            'misspelled metric setting' => [
                ['metrics' => ['a' => ['lable' => 'A', 'label' => 'A', 'type' => 'number']]],
                '[monitoring.targets.search.metrics.a] has unknown settings: lable',
            ],
            'metric without a label' => [
                ['metrics' => ['a' => ['type' => 'number']]],
                '[monitoring.targets.search.metrics.a] has no [label]',
            ],
            'metric with an empty label' => [
                ['metrics' => ['a' => ['label' => ' ', 'type' => 'number']]],
                '[monitoring.targets.search.metrics.a.label] must be a text',
            ],
            'metric without a type' => [
                ['metrics' => ['a' => ['label' => 'A']]],
                '[monitoring.targets.search.metrics.a] has no [type]',
            ],
            'metric that is not an array' => [
                ['metrics' => ['a' => 'number']],
                '[monitoring.targets.search.metrics.a] must be an array',
            ],
            'undefined primary metric' => [['primary_metric' => 'a'], 'primary metric [a]'],
            'misspelled threshold' => [
                ['thresholds' => ['a' => ['warn' => 1, 'critical' => 2]]],
                '[monitoring.targets.search.thresholds.a] has unknown settings: warn',
            ],
            'empty threshold' => [['thresholds' => ['a' => []]], 'warning or a critical limit'],
            'invalid id' => [[], 'lowercase slug', 'Search Engine'],
        ];
    }

    /**
     * @param  array<string, mixed>  $config
     */
    #[DataProvider('mistakesOutsideTheTargets')]
    public function test_mistakes_in_groups_and_defaults_are_reported(array $config, string $message)
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        new TargetRegistry($config);
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function mistakesOutsideTheTargets(): array
    {
        $group = fn (mixed $settings): array => ['groups' => ['services' => $settings]];

        return [
            'misspelled group setting' => [
                $group(['label' => 'Services', 'display' => 'cards', 'dispaly' => 'rows']),
                '[monitoring.groups.services] has unknown settings: dispaly',
            ],
            'group without a label' => [$group(['display' => 'cards']), '[monitoring.groups.services] has no [label]'],
            'group with an empty label' => [
                $group(['label' => '', 'display' => 'cards']),
                '[monitoring.groups.services.label] must be a text',
            ],
            'group without a display' => [$group(['label' => 'Services']), '[monitoring.groups.services] has no [display]'],
            'unknown display' => [
                $group(['label' => 'Services', 'display' => 'grid']),
                '[monitoring.groups.services.display] must be one of: cards, rows',
            ],
            'group that is not an array' => [$group('Services'), '[monitoring.groups.services] must be an array'],
            'misspelled default' => [['defaults' => ['intervall' => 60]], '[monitoring.defaults] has unknown settings: intervall'],
            'target that is not an array' => [['targets' => ['search' => 'Search']], '[monitoring.targets.search] must be an array'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function minimal(): array
    {
        return ['name' => 'Search', 'type' => 'Index', 'group' => 'services'];
    }

    /**
     * @param  array<string, array<string, mixed>>  $targets
     */
    private function registry(array $targets): TargetRegistry
    {
        return new TargetRegistry([
            'defaults' => ['icon' => 'server', 'interval' => 60, 'required' => true],
            'groups' => ['services' => ['label' => 'Services', 'display' => 'cards']],
            'targets' => $targets,
        ]);
    }
}
