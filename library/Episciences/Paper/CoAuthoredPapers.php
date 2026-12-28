<?php

declare(strict_types=1);

namespace Episciences\Paper;

use Episciences_Acl;
use Episciences_Auth;
use Episciences_User_Assignment;
use Zend_Db_Table_Abstract;

/**
 * Versions the logged user is a co-author of, looked up in one query for a page of papers.
 * Same rule as Episciences_Paper::isCoauthor(), which queries the co-authors of a single version.
 */
final class CoAuthoredPapers
{
    private function __construct()
    {
    }

    /**
     * The versions among $docIds the logged user is a co-author of, also under their original identity when they are
     * signed in as another user.
     *
     * @param list<int> $docIds
     * @return array<int, true> keyed by DOCID
     */
    public static function among(array $docIds): array
    {
        $uids = array_values(array_unique(array_filter(
            [(int)Episciences_Auth::getUid(), (int)Episciences_Auth::getOriginalIdentity()?->getUid()],
            static fn(int $uid): bool => $uid > 0
        )));
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();

        if ($docIds === [] || $uids === [] || $db === null) {
            return [];
        }

        $select = $db->select()
            ->distinct()
            ->from(T_ASSIGNMENTS, ['ITEMID'])
            ->where('ITEM = ?', Episciences_User_Assignment::ITEM_PAPER)
            ->where('ROLEID = ?', Episciences_Acl::ROLE_CO_AUTHOR)
            ->where('UID IN (?)', $uids)
            ->where('ITEMID IN (?)', $docIds);

        return array_fill_keys(array_map(intval(...), $db->fetchCol($select)), true);
    }
}
