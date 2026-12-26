<?php

declare(strict_types=1);

namespace Episciences\User;

use Episciences_Auth;
use Episciences_Review;
use Episciences_ReviewsManager;
use Episciences_User;

/**
 * Whether the current visitor may read the private details of a profile card (e-mail, language,
 * registration date, biography). ProfileAccess decides who may open a profile, not who reads these.
 *
 * - the person themself;
 * - the managers of the journal, for the people who hold a role in it. Guest editors and
 *   encapsulated editors only manage their own papers, not the members of the journal: same rule
 *   as the "Gérer la revue" panel of the dashboard.
 */
final class PrivateDetailsAccess
{
    public static function isAllowed(ProfileCard $card, int $rvId): bool
    {
        if ($card->uid === null) {
            return false;
        }

        return $card->uid === (int)Episciences_Auth::getUid()
            || (self::managesJournalMembers($rvId) && (new Episciences_User())->hasRoles($card->uid, $rvId));
    }

    private static function managesJournalMembers(int $rvId): bool
    {
        if (Episciences_Auth::isSecretary()) {
            return true;
        }

        if (!Episciences_Auth::isEditor($rvId, true)) {
            return false;
        }

        $journal = Episciences_ReviewsManager::find($rvId);

        return $journal instanceof Episciences_Review
            && !$journal->getSetting(Episciences_Review::SETTING_ENCAPSULATE_EDITORS);
    }
}
