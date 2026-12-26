<?php

declare(strict_types=1);

namespace Episciences\User;

use Episciences_View_Helper_GetAvatar;

/**
 * View model of the shared user profile card (partial `user/user_profile.phtml`).
 *
 * Normalizes the two identity shapes the card is rendered from — a registered account
 * (Episciences_User::toArray()) and an account-less reviewer invited by e-mail
 * (Episciences_User_Tmp::toArray()) — and decides who may see the private details.
 */
final class ProfileCard
{
    /**
     * @param array<int, array<string, mixed>> $affiliations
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
        $uid = isset($identity['uid']) ? (int)$identity['uid'] : 0;
        $roles = $identity['ROLES'][$rvId] ?? [];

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
            is_array($roles) ? array_values(array_map('strval', $roles)) : []
        );
    }

    public function isRegistered(): bool
    {
        return $this->uid !== null;
    }

    /**
     * E-mail, language, registration date and biography: for the person themself and the
     * managers of a journal this person belongs to (the caller checks that membership, the
     * viewer's role alone is not enough). The public profile (/user/view) is reachable
     * anonymously for any account.
     */
    public function canShowPrivateDetailsTo(int $viewerUid, bool $viewerManagesThisPerson): bool
    {
        return $viewerManagesThisPerson || ($this->uid !== null && $this->uid === $viewerUid);
    }

    /**
     * Initials avatar inlined as a data URI, for an account-less reviewer: they have neither uid
     * nor uuid to build a `/user/photo` URL. A registered account uses the profileLink() view helper.
     */
    public function initialsDataUri(): string
    {
        return 'data:image/svg+xml;base64,' . base64_encode(Episciences_View_Helper_GetAvatar::asSvg($this->name));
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

        return trim(sprintf('%s %s', $identity['firstname'] ?? '', $identity['lastname'] ?? ''));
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
     * @return array<int, array<string, mixed>>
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
