<?php

declare(strict_types=1);

namespace App\Monitoring\Domain;

enum ConfigurationState: string
{
    case Configured = 'configured';
    case NotConfigured = 'not_configured';
}
