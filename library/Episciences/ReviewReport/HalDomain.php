<?php

declare(strict_types=1);

namespace Episciences\ReviewReport;

/**
 * Code of a HAL domain, such as "math" or "spi.meca.solid"
 */
final class HalDomain
{
    public const string PATTERN = '/^[a-z][a-z0-9_-]*(?:\.[a-z0-9_-]+)*$/D';

    public static function isValid(string $code): bool
    {
        return strlen($code) <= 100 && preg_match(self::PATTERN, $code) === 1;
    }
}
