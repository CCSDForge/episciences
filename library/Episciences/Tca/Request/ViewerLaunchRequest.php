<?php

declare(strict_types=1);

namespace Episciences\Tca\Request;

use InvalidArgumentException;

/**
 * Body of POST /submissions/{id}/viewer-url (spec §4.5.2).
 *
 * Cross-journal isolation: the ~47 journals share one integration, so a submission indexed for journal A can show up
 * as a match in journal B. The EDITOR permission set grants may_view_match_submission_info, which would show the
 * other journal's submission details to an editor who has nothing to do with it: both overrides below are mandatory
 * (certification question 10).
 *
 * save_changes is false: changes made in the viewer are not saved, so SIMILARITY_UPDATED is never sent.
 */
final readonly class ViewerLaunchRequest
{
    public const string PERMISSION_SET = 'EDITOR';
    /** @var list<string> short codes only */
    public const array LOCALES = ['fr', 'en'];
    public const string DEFAULT_LOCALE = 'en';

    /**
     * @param int $viewerUid UID of the editorial user opening the report
     * @param string $locale interface language, "fr" or "en"; anything else falls back to "en"
     */
    public function __construct(
        public int $viewerUid,
        public string $locale = self::DEFAULT_LOCALE
    ) {
        if ($viewerUid <= 0) {
            throw new InvalidArgumentException('The viewer UID must be a positive integer.');
        }
    }

    public function sentLocale(): string
    {
        $locale = strtolower(substr(trim($this->locale), 0, 2));

        return in_array($locale, self::LOCALES, true) ? $locale : self::DEFAULT_LOCALE;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'viewer_user_id' => (string)$this->viewerUid,
            'locale' => $this->sentLocale(),
            'viewer_default_permission_set' => self::PERMISSION_SET,
            'viewer_permissions' => [
                'may_view_match_submission_info' => false,
                'may_view_submission_full_source' => false,
            ],
            'similarity' => [
                'view_settings' => ['save_changes' => false],
            ],
        ];
    }
}
