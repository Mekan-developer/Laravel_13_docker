<?php

declare(strict_types=1);

namespace App\Monitoring\Services;

use App\Monitoring\Domain\CheckExecution;
use App\Monitoring\Domain\CheckFailed;
use App\Monitoring\Domain\CheckFailureReason;
use App\Monitoring\Domain\CheckResult;
use App\Monitoring\Domain\ErrorOrigin;
use App\Monitoring\Domain\Target;
use DateTimeImmutable;
use Illuminate\Support\Facades\Date;
use InvalidArgumentException;
use Symfony\Component\Process\Exception\ExceptionInterface;
use Symfony\Component\Process\Process;

/**
 * The process of one check, seen from CheckRunner. Output that is not part of
 * the protocol is dropped without being kept or logged: it may contain anything.
 */
final class CheckProcess
{
    private readonly Process $process;

    private readonly DateTimeImmutable $startedAt;

    /** When the process is stopped, see now(). */
    private float $deadline;

    private string $buffer = '';

    private bool $ready = false;

    private CheckResult|CheckFailed|null $reported = null;

    /**
     * @param  list<string>  $command
     * @param  float  $limit  When the whole run ends, see now(). No deadline exceeds it.
     */
    public function __construct(
        array $command,
        private readonly Target $target,
        private readonly string $runId,
        private readonly ResultSerializer $serializer,
        float $bootSeconds,
        private readonly float $checkSeconds,
        private readonly float $limit,
    ) {
        $this->startedAt = Date::now()->toDateTimeImmutable();
        $this->deadline = min(self::now() + $bootSeconds, $limit);

        // Only these two ids are passed on. The process reads everything else from the configuration.
        $this->process = new Process([...$command, 'monitoring:check', $target->id, "--run={$runId}"], timeout: null);
        $this->process->disableOutput();
    }

    /**
     * Seconds of a clock that never goes back.
     */
    public static function now(): float
    {
        return hrtime(true) / 1e9;
    }

    /**
     * Starts the process when it has not been started, and reads what it wrote.
     *
     * @return CheckOutcome|null Null while the check is running. Otherwise the process has ended.
     */
    public function poll(): ?CheckOutcome
    {
        if (! $this->process->isStarted()) {
            try {
                $this->process->start(function (string $type, string $data): void {
                    if ($type === Process::OUT) {
                        $this->buffer .= $data;
                    }
                });
            } catch (ExceptionInterface $e) {
                return $this->outcome(new CheckFailed(CheckFailureReason::InternalError, ErrorOrigin::of($e)));
            }
        }

        $running = $this->process->isRunning();

        try {
            $this->read();
        } catch (InvalidArgumentException $e) {
            $this->stop();

            return $this->outcome(new CheckFailed(CheckFailureReason::InternalError, ErrorOrigin::of($e)));
        }

        $expired = self::now() >= $this->deadline;

        if ($running && ! $expired) {
            return null;
        }

        $this->stop();

        return $this->outcome($this->reported ?? new CheckFailed(
            $expired ? CheckFailureReason::Timeout : CheckFailureReason::InternalError,
        ));
    }

    /**
     * Linux ends the process itself, Windows also the ones it started.
     */
    public function stop(): void
    {
        $this->process->stop(0);
    }

    private function outcome(CheckResult|CheckFailed $outcome): CheckOutcome
    {
        return $outcome instanceof CheckResult
            ? new CheckOutcome(CheckExecution::completed($this->startedAt, $outcome))
            : new CheckOutcome(CheckExecution::failed($this->startedAt, $outcome->reason), $outcome->origin);
    }

    /**
     * @throws InvalidArgumentException When the process breaks the protocol.
     */
    private function read(): void
    {
        $lines = explode("\n", $this->buffer);
        $this->buffer = array_pop($lines);

        // Other output may come without any end of line.
        if (strlen($this->buffer) > CheckMessage::MAX_LENGTH) {
            $lines[] = $this->buffer;
            $this->buffer = '';
        }

        foreach ($lines as $line) {
            $message = CheckMessage::decode(rtrim($line, "\r"), $this->runId, $this->target->id, $this->serializer);

            if ($message !== null) {
                $this->receive($message);
            }
        }
    }

    private function receive(CheckMessage $message): void
    {
        $expected = $message->outcome === null ? ! $this->ready : $this->ready && $this->reported === null;

        if (! $expected) {
            throw new InvalidArgumentException('The messages of the check are out of order.');
        }

        if ($message->outcome === null) {
            $this->ready = true;
            $this->deadline = min(self::now() + $this->checkSeconds, $this->limit);
        } else {
            $this->reported = $message->outcome;
        }
    }
}
