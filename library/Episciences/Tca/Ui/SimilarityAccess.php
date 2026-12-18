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
