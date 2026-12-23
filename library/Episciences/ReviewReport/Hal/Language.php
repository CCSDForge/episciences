<?php

declare(strict_types=1);

namespace Episciences\ReviewReport\Hal;

/**
 * Language codes as HAL writes them: ISO 639-1, two letters
 */
final class Language
{
    public const string DEFAULT = 'en';

    /** Three-letter codes found in the records of the repositories */
    private const array THREE_LETTER_CODES = [
        'eng' => 'en', 'fra' => 'fr', 'fre' => 'fr', 'deu' => 'de', 'ger' => 'de',
        'spa' => 'es', 'ita' => 'it', 'por' => 'pt', 'rus' => 'ru',
    ];

    public static function normalize(mixed $code, string $default = self::DEFAULT): string
    {
        if (!is_string($code)) {
            return $default;
        }

        $language = strtolower(explode('-', str_replace('_', '-', trim($code)))[0]);

        return self::THREE_LETTER_CODES[$language] ?? (self::isValid($language) ? $language : $default);
    }

    public static function isValid(string $code): bool
    {
        return preg_match('/^[a-z]{2}$/D', $code) === 1;
    }
}
