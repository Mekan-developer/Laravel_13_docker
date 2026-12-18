<?php

namespace Tests\Feature\Monitoring;

use App\Monitoring\Domain\CheckFailureReason;
use App\Monitoring\Domain\ErrorOrigin;
use App\Monitoring\Domain\ExecutionState;
use App\Monitoring\Domain\Target;
use App\Monitoring\Services\CheckMessage;
use App\Monitoring\Services\CheckOutcome;
use App\Monitoring\Services\CheckProcess;
use App\Monitoring\Services\CheckRunner;
use App\Monitoring\Services\ResultSerializer;
use ErrorException;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use Tests\Unit\Monitoring\FakeCheck;

/**
 * The limits and the protocol, with the processes of fake-check.php.
 */
class CheckRunnerTest extends TestCase
{
    use RunsProcesses;

    private const RUN = '0199aaaa-bbbb-7ccc-8ddd-eeeeeeeeeeee';

    /** @var list<string> */
    private array $logged = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->createDirectory();
        Event::listen(function (MessageLogged $message) {
            $this->logged[] = $message->message;
        });
    }

    protected function tearDown(): void
    {
        $this->assertSame([], $this->logged);
        $this->deleteDirectory();

        parent::tearDown();
    }

    #[DataProvider('completed')]
    public function test_a_result_is_accepted(string $target)
    {
        $this->freezeSecond();
        $outcome = $this->runChecks([$target])[$target];

        $this->assertSame(ExecutionState::Completed, $outcome->execution->state);
        $this->assertSame(5, $outcome->execution->result?->responseTimeMs);
        $this->assertEquals(now()->toDateTimeImmutable(), $outcome->execution->attemptedAt);
        $this->assertNull($outcome->origin);
        $this->assertEnded($target);
    }

    /**
     * @return list<array{string}>
     */
    public static function completed(): array
    {
        return [['healthy'], ['windows-lines'], ['noisy'], ['in-pieces'], ['hanging-after-result'], ['crashing-after-result']];
    }

    public function test_a_failure_keeps_its_reason_and_origin()
    {
        $outcome = $this->runChecks(['failed'])['failed'];

        $this->assertFailed(CheckFailureReason::InvalidData, $outcome);
        $this->assertEquals(new ErrorOrigin('App\Broken', 'app/Broken.php', 7), $outcome->origin);
    }

    #[DataProvider('broken')]
    public function test_a_process_that_breaks_the_protocol_is_an_internal_error(string $target)
    {
        $startedAt = CheckProcess::now();
        $outcome = $this->runChecks([$target], checkSeconds: 20)[$target];

        $this->assertFailed(CheckFailureReason::InternalError, $outcome);
        $this->assertStringNotContainsString('secret', (string) json_encode($outcome));
        // It is stopped at once instead of at the end of its time.
        $this->assertLessThan(10, CheckProcess::now() - $startedAt);
        $this->assertEnded($target);
    }

    /**
     * @return list<array{string}>
     */
    public static function broken(): array
    {
        return [
            ['silent'], ['crashing'], ['result-without-ready'], ['ready-twice'], ['result-twice'], ['another-target'],
            ['another-version'], ['another-run'], ['invalid-json'], ['endless-message'],
        ];
    }

    #[DataProvider('expired')]
    public function test_a_process_that_takes_too_long_is_stopped(string $target, float $boot, float $check)
    {
        $startedAt = CheckProcess::now();
        $outcome = $this->runChecks([$target], $boot, $check)[$target];

        $this->assertFailed(CheckFailureReason::Timeout, $outcome);
        $this->assertNull($outcome->origin);
        $this->assertGreaterThanOrEqual(1, CheckProcess::now() - $startedAt);
        $this->assertLessThan(10, CheckProcess::now() - $startedAt);
        $this->assertEnded($target);
    }

    /**
     * @return list<array{string, float, float}>
     */
    public static function expired(): array
    {
        return [['never-ready', 1, 20], ['hanging', 20, 1], ['noisy-forever', 20, 1]];
    }

    public function test_the_time_of_the_check_starts_when_the_process_is_ready()
    {
        $outcome = $this->runChecks(['slow-boot'], checkSeconds: 1)['slow-boot'];

        $this->assertSame(ExecutionState::Completed, $outcome->execution->state);
    }

    public function test_one_check_does_not_affect_the_others()
    {
        $outcomes = $this->runChecks(['crashing', 'hanging', 'healthy', 'invalid-json', 'failed'], checkSeconds: 1);

        $reasons = array_map(fn (CheckOutcome $outcome) => $outcome->execution->failureReason, $outcomes);
        ksort($reasons);

        $this->assertSame([
            'crashing' => CheckFailureReason::InternalError,
            'failed' => CheckFailureReason::InvalidData,
            'hanging' => CheckFailureReason::Timeout,
            'healthy' => null,
            'invalid-json' => CheckFailureReason::InternalError,
        ], $reasons);
    }

    public function test_only_a_few_checks_run_at_the_same_time()
    {
        $targets = ['busy-1', 'busy-2', 'busy-3', 'busy-4', 'busy-5'];

        $this->assertCount(5, $this->runChecks($targets, concurrency: 2));

        $mostAtOnce = max(array_map(fn (string $started) => count(array_filter(
            $targets,
            fn (string $target) => $this->note($target, 'start') <= $this->note($started, 'start')
                && $this->note($target, 'end') > $this->note($started, 'start'),
        )), $targets));

        $this->assertSame(2, $mostAtOnce);
    }

    public function test_the_limit_of_the_whole_run_ends_every_check()
    {
        $startedAt = CheckProcess::now();
        $outcomes = $this->runChecks(['hanging', 'never-ready', 'healthy'], concurrency: 2, seconds: 1);

        $this->assertLessThan(10, CheckProcess::now() - $startedAt);
        $this->assertCount(3, $outcomes);

        foreach ($outcomes as $outcome) {
            $this->assertFailed(CheckFailureReason::Timeout, $outcome);
        }

        $this->assertFileDoesNotExist("{$this->directory}/healthy.pid");
        $this->assertEnded('hanging');
        $this->assertEnded('never-ready');
    }

    public function test_no_process_is_left_when_the_run_is_aborted()
    {
        // The run reaches the invalid target once "healthy" made room for it, while "hanging" still runs.
        $targets = [$this->target('hanging'), $this->target('healthy'), null];
        $runner = new CheckRunner($this->command(), new ResultSerializer, 20, 20, 2);

        try {
            $runner->run(self::RUN, $targets, 40);
            $this->fail('The run was not aborted.');
        } catch (ErrorException) {
            $this->assertFileExists("{$this->directory}/healthy.end");
        }

        $this->assertEnded('hanging');
    }

    public function test_only_the_ids_are_passed_as_arguments()
    {
        $this->runChecks(['healthy']);

        $this->assertSame(
            ['monitoring:check', 'healthy', '--run='.self::RUN],
            json_decode((string) file_get_contents("{$this->directory}/healthy.arguments")),
        );
    }

    public function test_the_limits_are_the_approved_ones()
    {
        $this->assertSame([10, 5, 65536], [CheckRunner::BOOT_SECONDS, CheckRunner::CHECK_SECONDS, CheckMessage::MAX_LENGTH]);
    }

    /**
     * @param  list<string>  $targets
     * @return array<string, CheckOutcome>
     */
    private function runChecks(
        array $targets,
        float $bootSeconds = 20,
        float $checkSeconds = 2,
        int $concurrency = 4,
        float $seconds = 40,
    ): array {
        $runner = new CheckRunner($this->command(), new ResultSerializer, $bootSeconds, $checkSeconds, $concurrency);

        return $runner->run(self::RUN, array_map($this->target(...), $targets), $seconds);
    }

    /**
     * @return list<string>
     */
    private function command(): array
    {
        return [PHP_BINARY, __DIR__.'/fake-check.php', $this->directory];
    }

    private function target(string $id): Target
    {
        return new Target($id, $id, 'type', 'icon', 'services', true, FakeCheck::class, 60, ['unreachable'], options: ['password' => 'secret']);
    }

    private function note(string $target, string $name): float
    {
        return (float) file_get_contents("{$this->directory}/{$target}.{$name}");
    }

    private function assertFailed(CheckFailureReason $reason, CheckOutcome $outcome): void
    {
        $this->assertSame(ExecutionState::Failed, $outcome->execution->state);
        $this->assertSame($reason, $outcome->execution->failureReason);
        $this->assertNull($outcome->execution->result);
    }

    private function assertEnded(string $target): void
    {
        $this->assertProcessEnds((int) $this->note($target, 'pid'), 2);
    }
}
