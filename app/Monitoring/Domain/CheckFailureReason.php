<?php

declare(strict_types=1);

namespace App\Monitoring\Domain;

/**
 * Why a check itself could not be carried out. A target that refuses a
 * connection or does not answer in time is not a failed check: that is a
 * critical condition.
 */
enum CheckFailureReason: string
{
    /** The check was interrupted because it exceeded the time the collector allows. */
    case Timeout = 'timeout';

    /** The target answered, but the answer could not be interpreted. */
    case InvalidData = 'invalid_data';

    /** The check is misconfigured or has a bug. */
    case InternalError = 'internal_error';
}
