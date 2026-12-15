<?php

declare(strict_types=1);

namespace App\Monitoring\Domain;

use InvalidArgumentException;

final readonly class Condition
{
    /**
     * @param  array<string, bool|float|int|string|null>  $params  Values for the translated message. They reach
     *                                                             the browser, so never put addresses, credentials
     *                                                             or exception messages here.
     */
    public function __construct(
        public string $key,
        public ConditionOutcome $outcome,
        public array $params = [],
    ) {
        if ($key === '') {
            throw new InvalidArgumentException('A condition key must not be empty.');
        }
    }
}
