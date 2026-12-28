<?php

declare(strict_types=1);

namespace Episciences\Tca\Ui;

use Episciences_Acl;
use Episciences_Auth;
use Episciences_Paper;
use Episciences_User_Assignment;
use RuntimeException;
use Zend_Db_Adapter_Abstract;
use Zend_Db_Select;
use Zend_Db_Table_Abstract;

/**
 * Who may see the similarity check of a paper, start it, open its report or download it (spec §6.2): chief editors,
 * administrators and secretaries; editors and guest editors only when assigned to the paper. Copy editors, reviewers
 * and authors may not, nor the co-authors of the paper, whatever their role.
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
    public static function allowsInList(Episciences_Paper $paper, bool $coAuthor): bool
    {
        if ($coAuthor) {
            return false;
        }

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
        if (self::coAuthoredAmong([(int)$paper->getDocid()]) !== []) {
            // The submitter is refused by the paper access rules of the page; the co-authors are refused here
            return false;
        }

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

    /**
     * The versions among $docIds the user is a co-author of, in one query (for a page of the paper list).
     *
     * @param list<int> $docIds
     * @return array<int, true> keyed by DOCID
     */
    public static function coAuthoredAmong(array $docIds): array
    {
        $query = self::coAuthoredQuery();

        if ($docIds === [] || !$query instanceof Zend_Db_Select) {
            return [];
        }

        $rows = self::db()->fetchCol($query->where('ITEMID IN (?)', $docIds));

        return array_fill_keys(array_map(intval(...), $rows), true);
    }

    /**
     * DOCIDs of the versions the user is a co-author of (column ITEMID): null for a visitor. As the submitter, the
     * user is also known by the original identity when an administrator acts as them.
     */
    public static function coAuthoredQuery(): ?Zend_Db_Select
    {
        $uids = array_values(array_unique(array_filter(
            [(int)Episciences_Auth::getUid(), (int)Episciences_Auth::getOriginalIdentity()?->getUid()],
            static fn(int $uid): bool => $uid > 0
        )));

        if ($uids === []) {
            return null;
        }

        return self::db()->select()
            ->from(T_ASSIGNMENTS, ['ITEMID'])
            ->where('ITEM = ?', Episciences_User_Assignment::ITEM_PAPER)
            ->where('ROLEID = ?', Episciences_Acl::ROLE_CO_AUTHOR)
            ->where('UID IN (?)', $uids);
    }

    private static function db(): Zend_Db_Adapter_Abstract
    {
        return Zend_Db_Table_Abstract::getDefaultAdapter() ?? throw new RuntimeException('No database adapter.');
    }
}
