<?php

declare(strict_types=1);

namespace App\Monitoring\Storage;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Times are written in UTC and with their offset, so the time zone of the
 * database session does not matter. SQLite stores them as text: the fixed
 * format makes them comparable there.
 */
final class StoredTime
{
    /**
     * A stored time that is further in the future than this came from a wrong
     * clock. It may be replaced, otherwise it would block every later update.
     */
    private const CLOCK_TOLERANCE_SECONDS = 60;

    public static function write(DateTimeImmutable $time): string
    {
        return $time->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.uP');
    }

    public static function read(string $value): DateTimeImmutable
    {
        return (new DateTimeImmutable($value))->setTimezone(new DateTimeZone('UTC'));
    }

    public static function latestPlausible(DateTimeImmutable $now): string
    {
        return self::write($now->modify('+'.self::CLOCK_TOLERANCE_SECONDS.' seconds'));
    }
}
