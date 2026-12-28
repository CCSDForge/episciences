<?php

declare(strict_types=1);

namespace Episciences\User;

use Episciences_Review;
use Zend_Db_Table_Abstract;

/**
 * Suggestions of the account autocompletion of the user forms, built from accounts of the directory:
 * accounts without name or e-mail address, ignored accounts and addresses never invited to review are left out.
 */
final class AccountSuggestions
{
    public const int MAX_RESULTS = 100;

    private function __construct()
    {
    }

    /**
     * @param iterable<mixed> $accounts accounts of the directory (UID, USERNAME, EMAIL, FIRSTNAME, LASTNAME columns)
     * @param array<int> $ignoredUids
     * @return list<array{id: int, email: string, user_name: string, full_name: string, label: string, locale: string}>
     */
    public static function fromAccounts(iterable $accounts, array $ignoredUids = []): array
    {
        $ignoredUidMap = array_flip($ignoredUids);
        $ignoredEmailMap = array_flip(self::ignoredEmails());
        $defaultLanguage = (string)Episciences_Review::getDefaultLanguage();

        $suggestions = [];
        foreach ($accounts as $account) {
            $suggestion = is_array($account) ? self::suggestion($account, $defaultLanguage) : null;
            if ($suggestion === null || isset($ignoredUidMap[$suggestion['id']]) || isset($ignoredEmailMap[$suggestion['email']])) {
                continue;
            }

            $suggestions[] = $suggestion;
            if (count($suggestions) >= self::MAX_RESULTS) {
                break;
            }
        }

        return $suggestions;
    }

    /**
     * @param array<mixed> $account
     * @return array{id: int, email: string, user_name: string, full_name: string, label: string, locale: string}|null
     */
    private static function suggestion(array $account, string $defaultLanguage): ?array
    {
        $uid = (int)self::text($account['UID'] ?? '');
        $email = self::text($account['EMAIL'] ?? '');
        $fullName = trim(self::text($account['FIRSTNAME'] ?? '') . ' ' . self::text($account['LASTNAME'] ?? ''));

        if ($fullName === '' || $email === '') {
            return null;
        }

        return [
            'id' => $uid,
            'email' => $email,
            'user_name' => self::text($account['USERNAME'] ?? ''),
            'full_name' => $fullName,
            'label' => $fullName . ' (' . $uid . ') - ' . $email,
            'locale' => self::localeOf($uid) ?? $defaultLanguage,
        ];
    }

    /**
     * Language of the account in Episciences, null when it has none
     */
    private static function localeOf(int $uid): ?string
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        if ($db === null) {
            return null;
        }

        $languageId = $db->fetchOne($db->select()->from(T_USERS, ['LANGUEID'])->where('`UID` = ?', $uid));

        return is_string($languageId) && $languageId !== '' ? $languageId : null;
    }

    /**
     * Addresses never invited to review (configuration of the platform)
     * @return list<string>
     */
    public static function ignoredEmails(): array
    {
        return defined('EPISCIENCES_IGNORED_EMAILS_WHEN_INVITING_REVIEWER')
            ? self::strings(EPISCIENCES_IGNORED_EMAILS_WHEN_INVITING_REVIEWER)
            : [];
    }

    /**
     * The value depends on the configuration of the platform
     * @return list<string>
     */
    private static function strings(mixed $values): array
    {
        return is_array($values) ? array_values(array_filter($values, 'is_string')) : [];
    }

    private static function text(mixed $value): string
    {
        return is_scalar($value) ? (string)$value : '';
    }
}
