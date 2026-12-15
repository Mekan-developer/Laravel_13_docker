<?php

declare(strict_types=1);

namespace App\Monitoring\Domain;

interface Check
{
    /**
     * Observe the target and report metrics and conditions.
     *
     * A check never decides the target's status: that is up to StatusResolver.
     * A target that is unreachable or does not answer in time is a critical
     * condition. Throw only when the check itself could not be carried out.
     *
     * @throws CheckFailed
     */
    public function run(Target $target): CheckResult;
}
