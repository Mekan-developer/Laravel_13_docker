<?php

declare(strict_types=1);

namespace App\Monitoring\Domain;

final readonly class MetricDefinition
{
    public function __construct(
        public string $key,
        public string $label,
        public MetricType $type,
    ) {}
}
