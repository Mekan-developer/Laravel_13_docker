<?php

declare(strict_types=1);

namespace App\Monitoring\Console;

use App\Monitoring\Domain\Check;
use App\Monitoring\Domain\CheckFailed;
use App\Monitoring\Domain\CheckFailureReason;
use App\Monitoring\Domain\CheckResult;
use App\Monitoring\Domain\ErrorOrigin;
use App\Monitoring\Services\CheckMessage;
use App\Monitoring\Services\CheckRunner;
use App\Monitoring\Services\ProcessDeadline;
use App\Monitoring\Services\ResultSerializer;
use App\Monitoring\Services\TargetRegistry;
use Illuminate\Console\Command;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

/**
 * The process that CheckRunner starts for one check. It reports every error to
 * its parent and logs none, since the messages may contain credentials.
 */
final class RunCheckCommand extends Command
{
    public const NAME = 'monitoring:check';

    /** The parent stops the process first. This much later it ends without one. */
    private const GRACE_SECONDS = 1;

    protected $signature = self::NAME.' {target : The id of the target} {--run= : The UUID of the run}';

    protected $description = 'Run one check for the monitoring collector';

    protected $hidden = true;

    /**
     * Called before any service provider is booted, which may already block.
     */
    public static function limitBoot(): void
    {
        ProcessDeadline::set(CheckRunner::BOOT_SECONDS + self::GRACE_SECONDS);
    }

    public function handle(Container $container, Repository $config, ResultSerializer $serializer): int
    {
        $targetId = $this->argument('target');
        $runId = $this->option('run');

        if (! Str::isUuid($runId)) {
            $this->components->error('The option --run must be the UUID of the run.');

            return self::INVALID;
        }

        ProcessDeadline::set(CheckRunner::CHECK_SECONDS + self::GRACE_SECONDS);

        // Nobody is waiting for the result when the parent is gone.
        if (! $this->send(CheckMessage::ready()->encode($runId, $targetId, $serializer))) {
            return self::FAILURE;
        }

        try {
            $message = CheckMessage::outcome($this->check($container, $config, $targetId))
                ->encode($runId, $targetId, $serializer);
        } catch (Throwable $e) {
            $message = CheckMessage::outcome(new CheckFailed(CheckFailureReason::InternalError, ErrorOrigin::of($e)))
                ->encode($runId, $targetId, $serializer);
        }

        return $this->send($message) ? self::SUCCESS : self::FAILURE;
    }

    private function check(Container $container, Repository $config, string $targetId): CheckResult|CheckFailed
    {
        $target = (new TargetRegistry($config->get('monitoring')))->find($targetId);

        if ($target?->check === null) {
            throw new InvalidArgumentException('The target does not exist or is not configured.');
        }

        $check = $container->make($target->check);

        if (! $check instanceof Check) {
            throw new InvalidArgumentException('The check of the target does not implement the interface.');
        }

        try {
            return $check->run($target);
        } catch (CheckFailed $e) {
            return $e;
        }
    }

    /**
     * Written directly, because the output of Artisan interprets tags and is
     * silent when the scheduler was started with --quiet. The check may have
     * left a line unfinished.
     */
    private function send(string $message): bool
    {
        $line = "\n{$message}\n";

        return @fwrite(STDOUT, $line) === strlen($line);
    }
}
