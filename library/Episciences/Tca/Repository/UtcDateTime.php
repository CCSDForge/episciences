<?php

declare(strict_types=1);

namespace Episciences\Tca\Repository;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Database datetimes of the Turnitin tables: written in UTC by the application, never by the database clock.
 */
final class UtcDateTime
{
    public const string FORMAT = 'Y-m-d H:i:s';

    private function __construct()
    {
    }

    public static function format(?DateTimeImmutable $date): ?string
    {
        return $date?->setTimezone(new DateTimeZone('UTC'))->format(self::FORMAT);
    }

    /** Null when the value is empty or not a database datetime. */
    public static function parse(?string $value): ?DateTimeImmutable
    {
        if ($value === null || $value === '') {
            return null;
        }

        $date = DateTimeImmutable::createFromFormat('!' . self::FORMAT, $value, new DateTimeZone('UTC'));

        return $date === false ? null : $date;
    }
}
