<?php

declare(strict_types=1);

namespace App\Monitoring\Services;

use App\Monitoring\Domain\CheckExecution;
use App\Monitoring\Domain\ErrorOrigin;

/**
 * How one check ended. The origin of an error is meant for the log only, so it
 * is not part of the execution that gets stored.
 */
final readonly class CheckOutcome
{
    public function __construct(
        public CheckExecution $execution,
        public ?ErrorOrigin $origin = null,
    ) {}
}
