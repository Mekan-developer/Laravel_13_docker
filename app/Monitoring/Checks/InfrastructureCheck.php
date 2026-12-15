<?php

declare(strict_types=1);

namespace App\Monitoring\Checks;

use App\Monitoring\Domain\Check;
use App\Monitoring\Domain\CheckFailed;
use App\Monitoring\Domain\CheckFailureReason;
use App\Monitoring\Domain\CheckResult;
use App\Monitoring\Domain\Condition;
use App\Monitoring\Domain\ConditionOutcome;
use App\Monitoring\Domain\ErrorOrigin;
use App\Monitoring\Domain\Metric;
use App\Monitoring\Domain\MetricDefinition;
use App\Monitoring\Domain\MetricUnavailableReason;
use App\Monitoring\Domain\Target;
use Throwable;

abstract class InfrastructureCheck implements Check
{
    final public function run(Target $target): CheckResult
    {
        try {
            return $this->observe($target);
        } catch (CheckFailed $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new CheckFailed(CheckFailureReason::InternalError, ErrorOrigin::of($e));
        }
    }

    abstract protected function observe(Target $target): CheckResult;

    protected function reachable(): Condition
    {
        return new Condition('unreachable', ConditionOutcome::Ok);
    }

    protected function unreachable(Target $target, UnreachableReason $reason): CheckResult
    {
        return new CheckResult(
            [new Condition('unreachable', ConditionOutcome::Critical, ['reason' => $reason->value])],
            array_map(
                fn (MetricDefinition $metric) => Metric::unavailable($metric->key, MetricUnavailableReason::Failed),
                $target->metrics,
            ),
        );
    }

    /**
     * A time limit from the target's options. It has to be set explicitly,
     * because the clients take zero for "no limit".
     */
    protected function seconds(Target $target, string $option): int|float
    {
        $seconds = $target->options[$option] ?? null;

        if ((! is_int($seconds) && ! is_float($seconds)) || $seconds <= 0) {
            throw new CheckFailed(CheckFailureReason::InternalError);
        }

        return $seconds;
    }

    protected function millisecondsSince(int $startedAt): float
    {
        return round((hrtime(true) - $startedAt) / 1e6, 2);
    }
}
