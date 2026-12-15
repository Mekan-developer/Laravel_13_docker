<?php

namespace Tests\Unit\Monitoring;

use App\Monitoring\Domain\CheckExecution;
use App\Monitoring\Domain\CheckFailureReason;
use App\Monitoring\Domain\MonitoringStatus;
use App\Monitoring\Domain\TargetObservation;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class TargetObservationTest extends TestCase
{
    public function test_a_target_that_was_not_checked_cannot_be_observed()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('has not been checked');

        new TargetObservation('redis', CheckExecution::pending(), MonitoringStatus::Unknown);
    }

    public function test_a_failed_check_says_nothing_about_the_target()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('must be unknown');

        new TargetObservation(
            'redis',
            CheckExecution::failed(new DateTimeImmutable, CheckFailureReason::Timeout),
            MonitoringStatus::Healthy,
        );
    }
}
