<?php

declare(strict_types=1);

namespace App\Monitoring\Domain;

use InvalidArgumentException;

/**
 * Limits for one measured value. Whether a higher or a lower value is worse
 * depends on the check that uses the threshold.
 */
final readonly class Threshold
{
    public function __construct(
        public int|float|null $warning = null,
        public int|float|null $critical = null,
    ) {
        if ($warning === null && $critical === null) {
            throw new InvalidArgumentException('A threshold needs a warning or a critical limit.');
        }
    }
}
