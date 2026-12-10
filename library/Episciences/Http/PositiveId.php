<?php

declare(strict_types=1);

namespace Episciences\Http;

/**
 * Identifier read from a request: a strictly positive integer, given as an int or as a string of digits.
 */
final class PositiveId
{
    private function __construct()
    {
    }

    /**
     * The identifier, or null for anything else (array, empty or non-numeric string, sign, exponent, zero)
     */
    public static function from(mixed $raw): ?int
    {
        if (is_int($raw)) {
            return $raw > 0 ? $raw : null;
        }

        if (!is_string($raw) || preg_match('/^\d{1,18}\z/', $raw) !== 1) {
            return null;
        }

        $id = (int)$raw;

        return $id > 0 ? $id : null;
    }
}
