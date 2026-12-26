<?php

declare(strict_types=1);

namespace Episciences\User;

use Episciences_Acl;

/**
 * View model of the shared user profile card (partial `user/profile_card.phtml`).
 *
 * Normalizes the two identity shapes the card is rendered from — a registered account
 * (Episciences_User::toArray()) and an account-less reviewer invited by e-mail
 * (Episciences_User_Tmp::toArray()). PrivateDetailsAccess decides who may read the private details.
 */
final class ProfileCard
{
    /**
     * @param array<int, array<mixed>> $affiliations
     * @param array<int, string> $webSites
     * @param array<int, string> $socialMedias
     * @param array<int, string> $roles role ids in the current journal
     */
    private function __construct(
        public readonly ?int $uid,
        public readonly string $name,
        public readonly ?string $email,
        public readonly ?string $orcid,
        public readonly array $affiliations,
        public readonly array $webSites,
        public readonly array $socialMedias,
        public readonly ?string $biography,
        public readonly ?string $languageCode,
        public readonly ?string $registrationDate,
        public readonly array $roles
    ) {
    }

    /**
     * @param array<string, mixed> $identity Episciences_User::toArray() or Episciences_User_Tmp::toArray()
     */
    public static function fromArray(array $identity, int $rvId): self
    {
        $uid = (int)self::nonEmptyString($identity['uid'] ?? null);
        $rolesByJournal = $identity['ROLES'] ?? null;

        return new self(
            $uid > 0 ? $uid : null,
            self::resolveName($identity),
            self::nonEmptyString($identity['email'] ?? null),
            self::nonEmptyString($identity['orcid'] ?? null),
            self::listOfArrays($identity['affiliations'] ?? null),
            self::listOfStrings($identity['web_sites'] ?? null),
            self::listOfStrings($identity['social_medias'] ?? null),
            self::nonEmptyString($identity['biography'] ?? null),
            self::nonEmptyString($identity['langueid'] ?? $identity['lang'] ?? null),
            self::formatDate($identity['time_registered'] ?? null),
            self::listOfStrings(is_array($rolesByJournal) ? ($rolesByJournal[$rvId] ?? null) : null)
        );
    }

    public function isRegistered(): bool
    {
        return $this->uid !== null;
    }

    /**
     * Roles worth showing: "member" says nothing next to another role.
     *
     * @return array<int, string>
     */
    public function displayedRoles(): array
    {
        return count($this->roles) > 1
            ? array_values(array_diff($this->roles, [Episciences_Acl::ROLE_MEMBER]))
            : $this->roles;
    }

    /**
     * @param array<string, mixed> $identity
     */
    private static function resolveName(array $identity): string
    {
        foreach (['SCREEN_NAME', 'screen_name', 'fullname'] as $key) {
            $name = self::nonEmptyString($identity[$key] ?? null);
            if ($name !== null) {
                return $name;
            }
        }

        return trim(self::nonEmptyString($identity['firstname'] ?? null) . ' ' . self::nonEmptyString($identity['lastname'] ?? null));
    }

    private static function nonEmptyString(mixed $value): ?string
    {
        if (!is_scalar($value)) {
            return null;
        }
        $value = trim((string)$value);
        return $value !== '' ? $value : null;
    }

    /**
     * A single value becomes a one-item list: Episciences_User::getSocialMedias() is a string.
     *
     * @return array<int, string>
     */
    private static function listOfStrings(mixed $value): array
    {
        if (is_scalar($value)) {
            $value = [$value];
        } elseif (!is_array($value)) {
            return [];
        }
        return array_values(array_filter(
            array_map(static fn($item): string => is_scalar($item) ? trim((string)$item) : '', $value),
            static fn(string $item): bool => $item !== ''
        ));
    }

    /**
     * @return array<int, array<mixed>>
     */
    private static function listOfArrays(mixed $value): array
    {
        return is_array($value) ? array_values(array_filter($value, 'is_array')) : [];
    }

    private static function formatDate(mixed $value): ?string
    {
        $value = self::nonEmptyString($value);
        if ($value === null) {
            return null;
        }
        $timestamp = ctype_digit($value) ? (int)$value : strtotime($value);
        return $timestamp !== false && $timestamp > 0 ? date('Y-m-d', $timestamp) : null;
    }
}
