<?php

declare(strict_types=1);

namespace App\Monitoring\Checks;

use Illuminate\Database\Connectors\PostgresConnector;
use SensitiveParameter;
use Throwable;

/**
 * Laravel connects a second time when the first attempt fails, which doubles
 * the time a check takes while the server is down.
 */
class SingleAttemptPostgresConnector extends PostgresConnector
{
    /**
     * @param  array<int, mixed>  $options
     */
    protected function tryAgainIfCausedByLostConnection(Throwable $e, $dsn, $username, #[SensitiveParameter] $password, $options)
    {
        throw $e;
    }
}
