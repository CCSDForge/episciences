<?php

declare(strict_types=1);

namespace Episciences\User;

use ZxcvbnPhp\Zxcvbn;

/**
 * Rules for a new account password (account creation, change from the profile, reset link). Passwords set before
 * keep working: they are only checked when they are chosen.
 *
 * Rather than composition rules ("1 uppercase, 1 digit..."), which lead to guessable passwords such as "Password1!"
 * (NIST SP 800-63B, 3.1.1.2), a password must be hard enough to guess: its zxcvbn score (0 to 4) is estimated
 * locally from common passwords, English words and names, keyboard sequences, dates, repetitions and the account
 * identifiers. The users of the site write in many languages: no language-specific list is added, the length
 * does most of the work. The browser shows a close estimate while typing (assets/password-strength.js, zxcvbn-ts,
 * whose word lists differ); the server decides.
 */
final class PasswordPolicy
{
    public const MIN_LENGTH = 12;

    /** Matches the maxlength of the password fields */
    public const MAX_LENGTH = 200;

    /**
     * zxcvbn score (about 10^10 guesses): refuses "common word + year + punctuation" passwords, accepts a phrase of
     * a few words or 12 random characters
     */
    public const MIN_SCORE = 4;

    /**
     * Characters taken into account by the estimate, which is much slower on long inputs: the rest of a longer
     * password only makes it harder to guess. Same value in assets/password-strength.js.
     */
    public const SCORED_LENGTH = 100;

    /** Name of the site, never part of a password */
    public const SITE_NAME = 'episciences';

    /** Shortest login or e-mail local part refused inside a password (shorter ones are too common) */
    private const PERSONAL_WORD_LENGTH = 4;

    /** Shortest part of an e-mail local part refused inside a password: "dupont" in jean.dupont, not "jean" */
    private const PERSONAL_PART_LENGTH = 5;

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
     * Whether the password contains the login, the e-mail address (its local part) or a long part of it (jean.dupont:
     * "dupont"), or the site name, ignoring case and separators: "JeanDupont2024" and "Jean.Dupont-75" are refused
     * @param list<?string> $identifiers
     */
    public static function containsPersonalWord(string $password, array $identifiers): bool
    {
        $password = self::letters($password);

        foreach (self::personalWords($identifiers) as $word) {
            if (str_contains($password, $word)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Words a password must not contain (see containsPersonalWord()), letters and digits only
     * @param list<?string> $identifiers
     * @return list<string>
     */
    public static function personalWords(array $identifiers): array
    {
        $words = [self::SITE_NAME];

        foreach ($identifiers as $identifier) {
            $local = explode('@', mb_strtolower(trim((string)$identifier), 'UTF-8'))[0];
            $words[] = self::letters($local);
            foreach (preg_split('/[^\p{L}\p{N}]+/u', $local) ?: [] as $part) {
                if (mb_strlen($part, 'UTF-8') >= self::PERSONAL_PART_LENGTH) {
                    $words[] = $part;
                }
            }
        }

        $words = array_filter($words, static fn(string $word): bool => mb_strlen($word, 'UTF-8') >= self::PERSONAL_WORD_LENGTH);

        return array_values(array_unique($words));
    }

    /**
     * zxcvbn score of a password, from 0 (very guessable) to 4
     * @param list<?string> $identifiers login and e-mail address of the account, guessable in its password
     */
    public static function score(string $password, array $identifiers = []): int
    {
        $result = (new Zxcvbn())->passwordStrength(
            mb_substr($password, 0, self::SCORED_LENGTH, 'UTF-8'),
            self::guessableWords($identifiers)
        );

        return (int)($result['score'] ?? 0);
    }

    /**
     * Words an attacker would try first: the account identifiers and their parts, the site words
     * @param list<?string> $identifiers
     * @return list<string>
     */
    public static function guessableWords(array $identifiers): array
    {
        $words = self::personalWords($identifiers);

        foreach ($identifiers as $identifier) {
            $identifier = mb_strtolower(trim((string)$identifier), 'UTF-8');
            foreach (preg_split('/[^\p{L}\p{N}]+/u', $identifier) ?: [] as $part) {
                if (mb_strlen($part, 'UTF-8') >= 3) {
                    $words[] = $part;
                }
            }
        }

        return array_values(array_unique($words));
    }

    /**
     * Lower-case letters and digits of a text, without the separators
     */
    private static function letters(string $value): string
    {
        return (string)preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower($value, 'UTF-8'));
    }
}
