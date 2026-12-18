<?php

namespace Tests\Feature\Monitoring;

use App\Monitoring\Domain\CheckExecution;
use App\Monitoring\Domain\CheckResult;
use App\Monitoring\Domain\Condition;
use App\Monitoring\Domain\ConditionOutcome;
use App\Monitoring\Domain\HeartbeatComponent;
use App\Monitoring\Domain\MonitoringStatus;
use App\Monitoring\Domain\TargetObservation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * With the targets of config/monitoring.php. The rules themselves are covered
 * by StatusResolverTest.
 */
class StatusCommandTest extends TestCase
{
    use RefreshDatabase, StorageFixtures;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo($this->time());
    }

    public function test_nothing_is_known_before_the_first_run()
    {
        $rows = $this->rows();

        $this->assertStringEndsWith('6 unknown, 1 not configured · unknown', $rows['Overall']);
        $this->assertStringEndsWith('never', $rows['Collector']);
        $this->assertStringEndsWith('pending · unknown', $rows['PostgreSQL']);
        $this->assertStringEndsWith('not configured · unknown', $rows['Database backup']);
    }

    public function test_every_target_is_listed_with_its_status_and_reason()
    {
        $this->storeRun();
        $this->travelTo($this->time('+20 seconds'));

        $rows = $this->rows();

        $this->assertStringEndsWith('2 healthy, 1 warning, 1 critical, 2 unknown, 1 not configured · critical', $rows['Overall']);
        $this->assertStringEndsWith('running · 20s before', $rows['Collector']);
        $this->assertStringEndsWith(' 20s before · healthy', $rows['PostgreSQL']);
        $this->assertStringEndsWith('check failed · timeout · last known: healthy · 20s before · unknown', $rows['Redis']);
        $this->assertStringEndsWith('unreachable · 20s before · critical', $rows['Nginx']);
        $this->assertStringEndsWith('paused · 20s before · warning', $rows['Scheduler']);
        $this->assertStringEndsWith('pending · unknown', $rows['Queue Worker']);
        $this->assertSame(
            ['Overall', 'Collector', 'PostgreSQL', 'Redis', 'Laravel App', 'Nginx', 'Queue Worker', 'Scheduler', 'Database backup'],
            array_keys($rows),
        );
    }

    /**
     * Nothing writes anything then, so it has to be noticed while reading.
     */
    public function test_a_stopped_scheduler_and_a_failing_collector_are_critical()
    {
        $this->storeRun();
        $this->travelTo($this->time('+181 seconds'));

        $rows = $this->rows();
        $this->assertStringEndsWith('· critical', $rows['Overall']);
        $this->assertStringEndsWith('stopped · scheduler stopped · 3m before', $rows['Collector']);
        $this->assertStringEndsWith('collector not running · last known: healthy · 3m before · unknown', $rows['PostgreSQL']);

        $this->heartbeats()->record(HeartbeatComponent::Scheduler, $this->time('+181 seconds'));

        $this->assertStringEndsWith('stopped · collector failing · 3m before', $this->rows()['Collector']);
    }

    public function test_it_only_reads()
    {
        $this->storeRun();
        DB::enableQueryLog();
        DB::connection()->flushQueryLog();

        $this->rows();

        $queries = array_column(DB::getQueryLog(), 'query');
        $this->assertNotEmpty($queries);

        foreach ($queries as $query) {
            $this->assertStringStartsWith('select ', $query);
        }
    }

    public function test_a_status_that_cannot_be_read_is_an_error_without_details()
    {
        $messages = [];
        Event::listen(function (MessageLogged $message) use (&$messages) {
            $messages[] = $message;
        });
        Schema::drop('monitoring_heartbeats');

        $this->assertSame(1, Artisan::call('monitoring:status'));

        $this->assertStringNotContainsString('monitoring_heartbeats', Artisan::output());
        $this->assertCount(1, $messages);
        $this->assertSame(['exception', 'file', 'line'], array_keys($messages[0]->context));
    }

    private function storeRun(): void
    {
        $observe = fn (string $id, string $condition, ConditionOutcome $outcome, MonitoringStatus $status) => new TargetObservation(
            $id,
            CheckExecution::completed($this->time(), new CheckResult([
                ...($id === 'scheduler' ? [new Condition('heartbeat_stale', ConditionOutcome::Ok)] : []),
                ...($id === 'app' ? [new Condition('unexpected_status', ConditionOutcome::Ok)] : []),
                new Condition($condition, $outcome, ['reason' => 'timeout']),
            ])),
            $status,
        );

        $this->heartbeats()->record(HeartbeatComponent::Scheduler, $this->time());
        $this->states()->saveRun(self::RUN, [$this->healthy('redis', '-1 minute')], $this->time('-1 minute'));
        $this->states()->saveRun(self::LATER_RUN, [
            $this->healthy('database'),
            $this->failed('redis'),
            $observe('app', 'unreachable', ConditionOutcome::Ok, MonitoringStatus::Healthy),
            $observe('nginx', 'unreachable', ConditionOutcome::Critical, MonitoringStatus::Critical),
            $observe('scheduler', 'paused', ConditionOutcome::Warning, MonitoringStatus::Warning),
            // It was removed from the configuration.
            $this->healthy('removed'),
        ], $this->time());
    }

    /**
     * In a narrow terminal there are no dots between the columns.
     *
     * @return array<string, string> The lines of the output, keyed by what they are about.
     */
    private function rows(): array
    {
        $this->assertSame(0, Artisan::call('monitoring:status'));

        $rows = [];

        foreach (array_filter(array_map(trim(...), explode("\n", Artisan::output()))) as $line) {
            $rows[trim((string) preg_split('/ \.+ | {2,}/', $line)[0])] = $line;
        }

        return $rows;
    }
}
