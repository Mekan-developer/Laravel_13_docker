<?php

use App\Monitoring\MonitoringServiceProvider;
use App\Providers\AppServiceProvider;
use App\Providers\FortifyServiceProvider;

return [
    AppServiceProvider::class,
    FortifyServiceProvider::class,
    MonitoringServiceProvider::class,
];
