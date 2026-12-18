<?php

namespace Tests\Feature\Monitoring;

use App\Monitoring\Domain\HeartbeatComponent;
use App\Monitoring\Domain\MonitoringStatus;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;

class PostgresCollectorTest extends PostgresTestCase
{
    use RunsProcesses, StorageFixtures;

    /** @var list<Process> */
    private array $processes = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->createDirectory();
    }

    protected function tearDown(): void
    {
        foreach ($this->processes as $process) {
            $process->stop(0);
        }

        if (isset($this->directory)) {
            $this->deleteDirectory();
        }

        parent::tearDown();
    }

    public function test_only_one_of_two_collectors_runs_at_the_same_time()
    {
        $inputs = [];

        foreach ([0, 1] as $number) {
            $inputs[$number] = new InputStream;
            $this->processes[$number] = new Process(
                [PHP_BINARY, __DIR__.'/collect.php', $this->directory],
                base_path(),
                input: $inputs[$number],
                timeout: 60,
            );
            $this->processes[$number]->start();
        }

        $this->waitFor(fn () => count(array_filter(
            $this->processes,
            fn (Process $process) => str_contains($process->getOutput(), 'ready'),
        )) === 2);

        foreach ($inputs as $input) {
            $input->write("go\n");
            $input->close();
        }

        // A process gets its input only while it is asked for its state, so both are asked in turn.
        $this->waitFor(fn () => array_filter($this->processes, fn (Process $process) => $process->isRunning()) === []);

        $results = array_map(
            fn (Process $process) => trim(str_replace('ready', '', $process->getOutput())),
            $this->processes,
        );
        sort($results);

        $this->assertSame(['collected', 'skipped'], $results);
        $this->assertSame(MonitoringStatus::Healthy, $this->states()->all()['busy']->lastKnownStatus);
        $this->assertNotNull($this->heartbeats()->find(HeartbeatComponent::Collector));
        $this->assertSame(0, DB::table('cache_locks')->count());
    }
}
