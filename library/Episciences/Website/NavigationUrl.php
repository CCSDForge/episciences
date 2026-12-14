<?php

declare(strict_types=1);

namespace Episciences\Website;

/**
 * Normalizes and validates navigation link URLs and window targets.
 */
final class NavigationUrl
{
    /** @var list<string> */
    public const array ALLOWED_TARGETS = ['_self', '_blank'];

    /** @var list<string> */
    public const array ALLOWED_HELPER_TARGETS = ['_blank', '_self', '_parent', '_top'];

    public static function isHttpUrl(mixed $value): bool
    {
        if (!is_string($value)) {
            return false;
        }

        $trimmed = trim($value);
        if ($trimmed === '' || preg_match('/[\x00-\x1f\x7f]/', $trimmed) === 1) {
            return false;
        }

        if (filter_var($trimmed, FILTER_VALIDATE_URL) === false) {
            return false;
        }

        $scheme = parse_url($trimmed, PHP_URL_SCHEME);
        return is_string($scheme) && in_array(strtolower($scheme), ['http', 'https'], true);
    }

    public static function isSafeNavigationHref(mixed $value): bool
    {
        if (!is_string($value)) {
            return false;
        }

        $trimmed = trim($value);
        if ($trimmed === '' || preg_match('/[\x00-\x1f\x7f]/', $trimmed) === 1) {
            return false;
        }

        $normalized = preg_replace('/[\x00-\x20\x7f]+/', '', $trimmed);
        if (!is_string($normalized) || $normalized === '' || self::leavesTheSiteWithoutScheme($normalized)) {
            return false;
        }

        if (preg_match('/^[a-z][a-z0-9+.\-]*:/i', $normalized) === 1) {
            return preg_match('/^(?:https?:\/\/|mailto:)/i', $normalized) === 1;
        }

        // Links without a scheme stay relative to the site (`/about`, `about.html`, `#top`):
        // existing menus store such values.
        return true;
    }

    /**
     * Protocol-relative forms that browsers resolve to another host (`//host`, `/\host`, `\\host`).
     */
    private static function leavesTheSiteWithoutScheme(string $href): bool
    {
        return str_starts_with($href, '//') || str_starts_with($href, '/\\') || str_starts_with($href, '\\');
    }

    public static function safeNavigationHref(mixed $value): string
    {
        if (!self::isSafeNavigationHref($value)) {
            return '';
        }

        /** @var string $value */
        return trim($value);
    }

    public static function sanitizeTarget(mixed $value, string $default = '_self'): string
    {
        return is_string($value) && in_array($value, self::ALLOWED_TARGETS, true) ? $value : $default;
    }

    public static function sanitizeHelperTarget(mixed $value): string
    {
        return is_string($value) && in_array($value, self::ALLOWED_HELPER_TARGETS, true) ? $value : '';
    }
}
