<?php

declare(strict_types=1);

namespace Episciences\ReviewReport;

/**
 * Plain text read from a request or from an external record, safe to put in an XML document
 */
final class Text
{
    /**
     * @param mixed $value anything else than a string gives an empty text
     */
    public static function clean(mixed $value, int $maxLength): string
    {
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8')) {
            return '';
        }

        // Characters that XML 1.0 forbids
        $allowed = (string)preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', $value);

        return mb_substr(trim((string)preg_replace('/\s+/u', ' ', $allowed)), 0, $maxLength);
    }
}
