<?php

namespace Tests\Feature\Monitoring;

use App\Monitoring\Domain\HeartbeatComponent;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;

/**
 * Two real processes store results for the same targets at the same time. The
 * test keeps its transaction open until the other process waits for it.
 */
class PostgresConcurrencyTest extends PostgresTestCase
{
    use StorageFixtures;

    private ?Process $process = null;

    private InputStream $input;

    protected function tearDown(): void
    {
        $this->process?->stop(0);

        parent::tearDown();
    }

    #[DataProvider('races')]
    public function test_the_newer_result_wins_whoever_is_first(
        bool $rowExists,
        string $othersTime,
        bool $commit,
        string $expectedRun,
    ) {
        if ($rowExists) {
            $this->states()->saveRun(self::RUN, [$this->failed('redis', '-1 hour')], $this->time('-1 hour'));
        }

        $this->startOther(self::LATER_RUN, $othersTime, 'redis');

        $this->connection()->beginTransaction();
        $this->states()->saveRun(self::RUN, [$this->failed('redis')], $this->time());
        $this->letOtherWait();
        $commit ? $this->connection()->commit() : $this->connection()->rollBack();

        $this->assertSame('saved', $this->finishOther());

        $state = $this->states()->all()['redis'];
        $newest = $expectedRun === self::RUN ? $this->time() : $this->time($othersTime);

        $this->assertSame($expectedRun, $state->runId);
        $this->assertEquals($newest, $state->execution->attemptedAt);
        $this->assertEquals($newest, $this->heartbeats()->find(HeartbeatComponent::Collector)?->lastBeatAt);
    }

    /**
     * @return array<string, array{bool, string, bool, string}>
     */
    public static function races(): array
    {
        return [
            'an older result waits for a new row' => [false, '-10 seconds', true, self::RUN],
            'an older result waits for an existing row' => [true, '-10 seconds', true, self::RUN],
            'a newer result waits for an existing row' => [true, '+10 seconds', true, self::LATER_RUN],
            'the first run is rolled back' => [true, '-10 seconds', false, self::LATER_RUN],
        ];
    }

    /**
     * The other process names the targets in the opposite order. If it locked
     * them that way, both would wait for each other.
     */
    public function test_two_runs_do_not_block_each_other()
    {
        $targets = [$this->healthy('app', '-1 hour'), $this->healthy('redis', '-1 hour')];
        $this->states()->saveRun(self::RUN, $targets, $this->time('-1 hour'));

        $this->startOther(self::LATER_RUN, '+10 seconds', 'redis', 'app');

        $this->connection()->beginTransaction();
        $this->states()->saveRun(self::RUN, [$this->healthy('app')], $this->time());
        $this->letOtherWait();
        $this->states()->saveRun(self::RUN, [$this->healthy('redis')], $this->time());
        $this->connection()->commit();

        $this->assertSame('saved', $this->finishOther());

        foreach ($this->states()->all() as $state) {
            $this->assertSame(self::LATER_RUN, $state->runId);
        }
    }

    private function connection(): Connection
    {
        // The connection is defined as soon as a store is needed.
        $this->states();

        return DB::connection('monitoring');
    }

    private function startOther(string $run, string $offset, string ...$targets): void
    {
        $this->input = new InputStream;
        $this->process = new Process(
            [PHP_BINARY, __DIR__.'/save-run.php', $run, $this->time($offset)->format('Y-m-d\TH:i:s.uP'), ...$targets],
            base_path(),
            input: $this->input,
            timeout: 60,
        );
        $this->process->start();

        // Starting the application can take some seconds.
        $this->waitUntil(fn () => str_contains($this->othersOutput(), "ready\n"), 30);
    }

    private function letOtherWait(): void
    {
        $this->input->write("go\n");

        $this->waitUntil(fn () => DB::connection('pgsql')->scalar(
            "select count(*) from pg_stat_activity where datname = current_database() and wait_event_type = 'Lock'",
        ) > 0, 5);
    }

    private function finishOther(): string
    {
        $this->input->close();
        $this->process?->wait();

        return trim(str_replace("ready\n", '', $this->othersOutput()));
    }

    private function othersOutput(): string
    {
        return str_replace("\r", '', (string) $this->process?->getOutput());
    }

    private function waitUntil(callable $condition, int $seconds): void
    {
        $deadline = microtime(true) + $seconds;

        while (! $condition()) {
            if (microtime(true) > $deadline || ! $this->process?->isRunning()) {
                $this->fail('The other process did not get as far as expected.');
            }

            usleep(20_000);
        }
    }
}
