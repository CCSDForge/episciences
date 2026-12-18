<?php

declare(strict_types=1);

namespace Episciences\Tca\Ui;

use Episciences_Auth;
use Episciences_Paper;

/**
 * Who may see the similarity check of a paper, start it, open its report or download it (spec §6.2): chief editors,
 * administrators and secretaries; editors and guest editors only when assigned to the paper. Copy editors, reviewers
 * and authors may not.
 *
 * Stricter than the paper management page, where an editor who is not assigned may act unless the journal
 * encapsulates its editors. Checked by the controller after the paper access rules of the page (journal, own
 * submission, conflict of interest).
 */
final class SimilarityAccess
{
    /** Whether the user may see the similarity check of some papers of the journal (paper list column). */
    public static function mayUseSomePapers(): bool
    {
        return Episciences_Auth::isSecretary() || Episciences_Auth::isEditor() || Episciences_Auth::isGuestEditor();
    }

    /**
     * Whether the user may see the similarity check of every paper of the journal: only then may the paper list be
     * sorted by score, which would otherwise reveal the order of the scores hidden to them.
     */
    public static function mayUseEveryPaper(): bool
    {
        return Episciences_Auth::isSecretary();
    }

    /**
     * allows() for a row of the paper list, without a query per row: the rows are the current versions, whose editors
     * the list has already loaded (Episciences_Paper::getEditors()).
     */
    public static function allowsInList(Episciences_Paper $paper): bool
    {
        if (Episciences_Auth::isSecretary()) {
            return true;
        }

        if (!Episciences_Auth::isEditor() && !Episciences_Auth::isGuestEditor()) {
            return false;
        }

        return array_key_exists((int)Episciences_Auth::getUid(), $paper->getEditors());
    }

    public static function allows(Episciences_Paper $paper): bool
    {
        if (Episciences_Auth::isSecretary()) {
            // Secretaries, administrators, chief editors (and platform administrators)
            return true;
        }

        if (!Episciences_Auth::isEditor() && !Episciences_Auth::isGuestEditor()) {
            return false;
        }

        // Editors and guest editors are assigned with the editor role, on this version or on the latest one
        return $paper->isAssignedEditor((int)Episciences_Auth::getUid());
    }
}
