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

    /**
     * Whether these roles handle every paper of a journal, the copy editors included: without it, only the assigned papers.
     *
     * The role of editor is checked first: the journal that encapsulates its editors also restricts those who are copy
     * editors, even if it does not encapsulate its copy editors.
     */
    public static function rolesHandleEveryPaper(
        bool $isSecretary,
        bool $isEditor,
        bool $isCopyEditor,
        bool $encapsulateEditors,
        bool $encapsulateCopyEditors
    ): bool {
        if ($isSecretary) {
            return true;
        }

        if ($isEditor) {
            return !$encapsulateEditors;
        }

        return $isCopyEditor && !$encapsulateCopyEditors;
    }
}
