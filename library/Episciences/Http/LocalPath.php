<?php

declare(strict_types=1);

namespace Episciences\Http;

/**
 * Redirection target read from a request: a path of this site only.
 */
final class LocalPath
{
    private function __construct()
    {
    }

    /**
     * The path, or null for anything else: another host ("//host", "/\host"), a URL with a scheme,
     * a relative path, control characters, a value that is not a string
     */
    public static function from(mixed $raw): ?string
    {
        if (!is_string($raw) || !str_starts_with($raw, '/') || str_starts_with($raw, '//')) {
            return null;
        }

        return str_contains($raw, '\\') || preg_match('/[\x00-\x1F\x7F]/', $raw) === 1 ? null : $raw;
    }
}
