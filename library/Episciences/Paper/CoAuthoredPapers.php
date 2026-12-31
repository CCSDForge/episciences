<?php

declare(strict_types=1);

namespace Episciences\Paper;

use Episciences_Acl;
use Episciences_Auth;
use Episciences_User_Assignment;
use Zend_Db_Adapter_Abstract;
use Zend_Db_Select;
use Zend_Db_Table_Abstract;

/**
 * Papers the logged user is a co-author of, in any version, also under their original identity when they are signed
 * in as another user. For the rules of the editorial staff: a co-author never handles any version of their paper. The
 * rights of an author remain those of the versions they are a co-author of (Episciences_Paper::isCoauthor()).
 */
final class CoAuthoredPapers
{
    private function __construct()
    {
    }

    /**
     * The versions among $docIds that belong to a co-authored paper, looked up in one query.
     *
     * @param list<int> $docIds
     * @return array<int, true> keyed by DOCID
     */
    public static function among(array $docIds): array
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $select = $docIds === [] || $db === null ? null : self::docIdsQuery($db);

        if ($db === null || $select === null) {
            return [];
        }

        $select->where('paper.DOCID IN (?)', $docIds);

        return array_fill_keys(array_map(intval(...), $db->fetchCol($select)), true);
    }

    /**
     * DOCID of every version of the co-authored papers of the current journal; null when nobody is logged in.
     */
    public static function docIdsQuery(Zend_Db_Adapter_Abstract $db): ?Zend_Db_Select
    {
        $uids = array_values(array_unique(array_filter(
            [(int)Episciences_Auth::getUid(), (int)Episciences_Auth::getOriginalIdentity()?->getUid()],
            static fn(int $uid): bool => $uid > 0
        )));

        if ($uids === []) {
            return null;
        }

        // A co-author is assigned to a version, and copied to the next ones only
        return $db->select()
            ->distinct()
            ->from(['co_author' => T_ASSIGNMENTS], [])
            ->join(['co_authored' => T_PAPERS], 'co_authored.DOCID = co_author.ITEMID', [])
            ->join(['paper' => T_PAPERS], 'paper.PAPERID = co_authored.PAPERID', ['DOCID'])
            ->where('paper.RVID = ?', RVID)
            ->where('co_author.ITEM = ?', Episciences_User_Assignment::ITEM_PAPER)
            ->where('co_author.ROLEID = ?', Episciences_Acl::ROLE_CO_AUTHOR)
            ->where('co_author.TMP_USER = 0')
            ->where('co_author.UID IN (?)', $uids);
    }
}
