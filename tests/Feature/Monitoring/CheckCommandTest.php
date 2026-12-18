<?php

namespace Tests\Feature\Monitoring;

use App\Monitoring\Checks\HttpCheck;
use App\Monitoring\Checks\PostgresCheck;
use App\Monitoring\Console\RunCheckCommand;
use App\Monitoring\Domain\CheckFailureReason;
use App\Monitoring\Domain\ConditionOutcome;
use App\Monitoring\Domain\ExecutionState;
use App\Monitoring\Domain\Target;
use App\Monitoring\Services\CheckOutcome;
use App\Monitoring\Services\CheckRunner;
use App\Monitoring\Services\ResultSerializer;
use App\Monitoring\Services\TargetRegistry;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\RequiresOperatingSystem;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use RuntimeException;
use Symfony\Component\Process\Process;
use Tests\TestCase;
use Tests\Unit\Monitoring\FakeCheck;
use Tests\Unit\Monitoring\ScriptedServer;

/**
 * Real processes of Artisan. They get more time to start than the collector
 * allows, because a slow disk is not what is tested here.
 */
class CheckCommandTest extends TestCase
{
    use RunsProcesses;

    private const RUN = '0199aaaa-bbbb-7ccc-8ddd-eeeeeeeeeeee';

    protected function setUp(): void
    {
        parent::setUp();

        $this->createDirectory();
    }

    protected function tearDown(): void
    {
        unset($_ENV['MONITORING_TEST'], $_ENV['SHELL_VERBOSITY']);
        $this->deleteDirectory();

        parent::tearDown();
    }

    public function test_the_runner_of_the_application_starts_artisan()
    {
        $target = new Target('missing', 'Missing', 'type', 'icon', 'services', true, FakeCheck::class, 60, ['unreachable']);

        $outcome = $this->app->make(CheckRunner::class)->run(self::RUN, [$target], 40)['missing'];

        // The process knows the targets of the configuration only, whatever its parent asks for.
        $this->assertSame(CheckFailureReason::InternalError, $outcome->execution->failureReason);
        $this->assertSame(InvalidArgumentException::class, $outcome->origin?->exception);
        $this->assertSame('app/Monitoring/Console/RunCheckCommand.php', $outcome->origin->file);
    }

    public function test_the_command_is_hidden_and_needs_a_run()
    {
        $this->assertTrue($this->app->make(RunCheckCommand::class)->isHidden());

        $this->artisan('monitoring:check', ['target' => 'database'])->assertExitCode(2);
        $this->artisan('monitoring:check', ['target' => 'database', '--run' => 'secret'])->assertExitCode(2);
    }

    /**
     * A target that does not answer in time is critical. It must not be taken
     * for a check that did not end in time, which makes the target unknown.
     */
    public function test_results_and_errors_of_real_checks_arrive()
    {
        $healthy = new ScriptedServer("HTTP/1.1 200 OK\r\nContent-Length: 0\r\nConnection: close\r\n\r\n");
        $silent = new ScriptedServer;

        // The scheduler passes this on when it was started with --quiet.
        $_ENV['SHELL_VERBOSITY'] = '-1';

        $outcomes = $this->runChecks([
            'healthy' => $this->http($healthy),
            'silent' => $this->http($silent),
            'throwing' => ['check' => ThrowingCheck::class],
        ], checkSeconds: 5);

        $result = $outcomes['healthy']->execution->result;
        $this->assertSame(ConditionOutcome::Ok, $result?->conditions['unreachable']->outcome);
        $this->assertSame(['value' => '200'], $result->metrics['http_status']->data);

        $result = $outcomes['silent']->execution->result;
        $this->assertSame(ExecutionState::Completed, $outcomes['silent']->execution->state);
        $this->assertSame(ConditionOutcome::Critical, $result?->conditions['unreachable']->outcome);
        $this->assertSame(['reason' => 'timeout'], $result->conditions['unreachable']->params);

        $this->assertSame(CheckFailureReason::InternalError, $outcomes['throwing']->execution->failureReason);
        $this->assertSame(
            [RuntimeException::class, 'tests/Feature/Monitoring/ThrowingCheck.php'],
            [$outcomes['throwing']->origin?->exception, $outcomes['throwing']->origin?->file],
        );
        $this->assertStringNotContainsString('secret', (string) json_encode($outcomes));
    }

    #[RequiresPhpExtension('pdo_pgsql')]
    public function test_a_check_that_is_blocked_inside_a_client_library_is_stopped()
    {
        $server = new ScriptedServer;

        $outcome = $this->runChecks(['blocked' => $this->blockedPostgres()], $server, checkSeconds: 1)['blocked'];

        $this->assertSame(CheckFailureReason::Timeout, $outcome->execution->failureReason);
        $this->assertProcessEnds((int) file_get_contents("{$this->directory}/blocked.pid"), 2);
    }

    /**
     * Nobody is left to stop these processes, so the system has to. One of them
     * is blocked before Artisan even knows its command.
     */
    #[RequiresOperatingSystem('Linux')]
    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('pdo_pgsql')]
    public function test_processes_end_by_themselves_when_the_collector_is_killed()
    {
        $server = new ScriptedServer;
        $this->configure(['blocked' => $this->blockedPostgres()], $server);
        $collector = new Process([PHP_BINARY, __DIR__.'/run-checks.php', 'blocked', 'blocked-boot']);
        $collector->start();

        $this->waitFor(fn () => (int) @file_get_contents("{$this->directory}/blocked.pid") > 0
            && (int) @file_get_contents("{$this->directory}/blocked-boot.pid") > 0);
        $blocked = (int) file_get_contents("{$this->directory}/blocked.pid");
        $blockedBoot = (int) file_get_contents("{$this->directory}/blocked-boot.pid");

        // The first one is booted soon after its note, and then blocked by its check.
        usleep(2_000_000);
        $collector->signal(SIGKILL);
        $this->assertProcessEnds((int) $collector->getPid(), 2);
        $this->assertTrue($this->isRunning($blocked));
        $this->assertTrue($this->isRunning($blockedBoot));

        // The server keeps both connections open for longer than this.
        $this->assertProcessEnds($blocked, CheckRunner::CHECK_SECONDS + 3);
        $this->assertTrue($this->isRunning($blockedBoot));
        $this->assertProcessEnds($blockedBoot, CheckRunner::BOOT_SECONDS + 3 - CheckRunner::CHECK_SECONDS);
    }

    /**
     * @param  array<string, array<string, mixed>>  $targets  Settings that differ from those of the "app" target.
     * @return array<string, CheckOutcome>
     */
    private function runChecks(array $targets, ?ScriptedServer $server = null, float $checkSeconds = 5): array
    {
        $config = $this->configure($targets, $server);
        $runner = new CheckRunner([PHP_BINARY, __DIR__.'/run-check.php'], new ResultSerializer, 60, $checkSeconds);

        return $runner->run(self::RUN, array_values((new TargetRegistry($config))->targets), 90);
    }

    /**
     * @param  array<string, array<string, mixed>>  $targets
     * @return array<string, mixed>
     */
    private function configure(array $targets, ?ScriptedServer $server = null): array
    {
        $config = config('monitoring');
        $config['targets'] = array_map(fn (array $target) => [...$config['targets']['app'], ...$target], $targets);

        // Processes inherit this, but not what only putenv() knows.
        $_ENV['MONITORING_TEST'] = $this->directory;
        file_put_contents("{$this->directory}/test.json", json_encode([
            'targets' => $config['targets'],
            'connection' => [
                'driver' => 'pgsql',
                'host' => '127.0.0.1',
                'port' => $server?->port,
                'database' => 'secret-database',
                'username' => 'secret-user',
                'password' => 'secret-password',
            ],
        ], JSON_THROW_ON_ERROR));

        return $config;
    }

    /**
     * @return array<string, mixed>
     */
    private function http(ScriptedServer $server): array
    {
        return [
            'check' => HttpCheck::class,
            'options' => ['url' => "http://127.0.0.1:{$server->port}/", 'connect_timeout' => 1, 'timeout' => 1],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function blockedPostgres(): array
    {
        return [
            'check' => PostgresCheck::class,
            'options' => ['connection' => 'silent', 'connect_timeout' => 25, 'query_timeout' => 1],
        ];
    }
}
