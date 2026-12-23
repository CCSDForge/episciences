<?php

declare(strict_types=1);

namespace Episciences\Tca\Messenger\Message;

/**
 * Reading back a row of the dispatch-failure store, whose values come back as strings or null.
 */
trait FailureRow
{
    /** @param array<string, mixed> $row */
    private static function rowString(array $row, string $key): string
    {
        $value = $row[$key] ?? null;

        return is_scalar($value) ? (string)$value : '';
    }

    /** @param array<string, mixed> $row */
    private static function rowEventId(array $row): ?int
    {
        $value = $row['webhook_event_id'] ?? null;

        return is_numeric($value) ? (int)$value : null;
    }
}
