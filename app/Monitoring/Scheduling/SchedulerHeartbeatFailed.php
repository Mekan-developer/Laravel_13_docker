<?php

declare(strict_types=1);

namespace App\Monitoring\Scheduling;

use App\Monitoring\Domain\ErrorOrigin;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * It deliberately does not carry the original error: the message of a database
 * error names the server, the database and the query.
 */
final class SchedulerHeartbeatFailed extends RuntimeException
{
    public function __construct(public readonly ErrorOrigin $origin)
    {
        parent::__construct('The scheduler heartbeat could not be stored.');
    }

    /**
     * Laravel calls this instead of writing the message and the stack trace.
     */
    public function report(LoggerInterface $logger): void
    {
        $logger->error($this->getMessage(), get_object_vars($this->origin));
    }
}
