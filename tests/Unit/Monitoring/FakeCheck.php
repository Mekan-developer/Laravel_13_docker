<?php

namespace Tests\Unit\Monitoring;

use App\Monitoring\Domain\Check;
use App\Monitoring\Domain\CheckResult;
use App\Monitoring\Domain\Target;

class FakeCheck implements Check
{
    public function run(Target $target): CheckResult
    {
        return new CheckResult([]);
    }
}
