<?php

declare(strict_types=1);

namespace Episciences\User;

/**
 * Rules for a new account password (account creation, change from the profile, reset link). Passwords set before
 * keep working: they are only checked when they are chosen.
 */
final class PasswordPolicy
{
    public const MIN_LENGTH = 12;

    /** Matches the maxlength of the password fields */
    public const MAX_LENGTH = 200;

    private function __construct()
    {
    }

    /**
     * Number of characters (not bytes) of a password
     */
    public static function length(string $password): int
    {
        return mb_strlen($password, 'UTF-8');
    }

    /**
     * Whether the password is one of the account identifiers (login, e-mail address), ignoring case and surrounding spaces
     * @param list<?string> $identifiers
     */
    public static function isAnIdentifier(string $password, array $identifiers): bool
    {
        $password = self::comparable($password);

        foreach ($identifiers as $identifier) {
            if ($identifier !== null && self::comparable($identifier) !== '' && self::comparable($identifier) === $password) {
                return true;
            }
        }

        return false;
    }

    private static function comparable(string $value): string
    {
        return mb_strtolower(trim($value), 'UTF-8');
    }
}
