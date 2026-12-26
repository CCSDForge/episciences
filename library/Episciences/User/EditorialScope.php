<?php

declare(strict_types=1);

namespace Episciences\User;

use Episciences_Auth;
use Episciences_Review;

/**
 * Part of the journal the logged user manages.
 */
final class EditorialScope
{
    private function __construct()
    {
    }

    /**
     * Whether the logged user manages every paper of the journal ("Gérer la revue"), not only the assigned ones:
     * the secretaries, administrators and chief editors, and the editors unless the journal encapsulates them.
     *
     * @param Episciences_Review|null $journal current journal, null when it is unknown: the editors are then restricted
     */
    public static function managesEveryPaper(?Episciences_Review $journal): bool
    {
        if (Episciences_Auth::isSecretary()) {
            return true;
        }

        return $journal !== null
            && Episciences_Auth::isEditor(RVID, true)
            && !$journal->getSetting(Episciences_Review::SETTING_ENCAPSULATE_EDITORS);
    }
}
