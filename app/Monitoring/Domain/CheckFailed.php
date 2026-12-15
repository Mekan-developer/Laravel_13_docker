<?php

declare(strict_types=1);

namespace App\Monitoring\Domain;

use RuntimeException;

/**
 * The check itself could not be carried out, so nothing is known about the
 * target. It deliberately accepts neither a message nor a previous exception:
 * those may contain addresses or credentials. An unexpected error may leave its
 * origin, which is meant for the log and never for results or the browser.
 */
final class CheckFailed extends RuntimeException
{
    public function __construct(
        public readonly CheckFailureReason $reason,
        public readonly ?ErrorOrigin $origin = null,
    ) {
        parent::__construct("The check could not be carried out: {$reason->value}.");
    }
}
