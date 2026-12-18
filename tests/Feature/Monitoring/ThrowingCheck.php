<?php

namespace Tests\Feature\Monitoring;

use App\Monitoring\Domain\Check;
use App\Monitoring\Domain\CheckResult;
use App\Monitoring\Domain\Target;
use RuntimeException;

/**
 * Breaks the rule that a check only throws CheckFailed.
 */
class ThrowingCheck implements Check
{
    public function run(Target $target): CheckResult
    {
        echo 'secret-password';

        throw new RuntimeException('secret-password');
    }
}
