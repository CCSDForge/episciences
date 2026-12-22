<?php

use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

class Episciences_User_AssignmentsManager
{
    private static ?CacheItemPoolInterface $_cachePool = null;

    /**
     * Set the cache pool (useful for dependency injection in tests)
     */
    public static function setCachePool(CacheItemPoolInterface $cachePool): void
    {
        self::$_cachePool = $cachePool;
    }

    /**
     * Get the cache pool (ArrayAdapter by default)
     */
    public static function getCachePool(): CacheItemPoolInterface
    {
        if (self::$_cachePool === null) {
            self::$_cachePool = new ArrayAdapter();
        }
        return self::$_cachePool;
    }

    /**
     * fetch user assignments list (default: only fetch most recent assignment for each user)
     * @param array $params
     * @param bool $fetchLastOnly
     * @return array|Episciences_User_Assignment[]
     */
    public static function getList(array $params, $fetchLastOnly = true)
    {
        $cachePool = self::getCachePool();
        $cacheKey = 'assignments_list_' . md5(serialize($params) . '_' . ($fetchLastOnly ? '1' : '0'));
        $cacheItem = $cachePool->getItem($cacheKey);

        if (!$cacheItem->isHit()) {
            $db = Zend_Db_Table_Abstract::getDefaultAdapter();

            // the latest assignment to each item (highest ID: two assignments can have the same date)
            $subquery = $db->select()
                ->from(T_ASSIGNMENTS, array('LAST_ID' => new Zend_Db_Expr('MAX(ID)')))
                ->group('ITEMID');

            $select = $db->select()
                ->from(array('a' => T_ASSIGNMENTS), '*');


            foreach ($params as $param => $value) {
                if (is_array($value)) {
                    if (strtolower($param) !== 'status') {
                        $subquery->where("$param IN (?)", $value);
                    }
                    $select->where("$param IN (?)", $value);
                } else {
                    if (strtolower($param) !== 'status') {
                        $subquery->where("$param = ?", $value);
                    }
                    $select->where("$param = ?", $value);
                }
            }

            if ($fetchLastOnly) {
                $select->join(array('b' => $subquery), 'a.ID = b.LAST_ID', array());
            }

            $result = array();
            $data = $db->fetchAssoc($select);

            foreach ($data as $assignment) {
                $oAssignment = new Episciences_User_Assignment($assignment);
                $result[$oAssignment->getItemid()] = $oAssignment;
            }

            $cacheItem->set($result);
            $cachePool->save($cacheItem);
        }

        return $cacheItem->get();
    }

    /**
     * @param $id
     * @return bool|Episciences_User_Assignment
     */
    public static function findById($id)
    {
        if (!is_numeric($id)) {
            return false;
        }

        return self::find(array('ID' => $id));
    }

    /**
     * @param array $params
     * @return bool|Episciences_User_Assignment
     */
    public static function find(array $params)
    {
        $cachePool = self::getCachePool();
        $cacheKey = 'assignments_find_' . md5(serialize($params));
        $cacheItem = $cachePool->getItem($cacheKey);

        if (!$cacheItem->isHit()) {
            $sql = self::findQuery($params, $db = Zend_Db_Table_Abstract::getDefaultAdapter());

            if ($sql === null) {
                $result = false;
            } else {
                $data = $db->fetchRow($sql);
                $result = empty($data) ? false : new Episciences_User_Assignment($data);
            }

            $cacheItem->set($result);
            $cachePool->save($cacheItem);
        }

        return $cacheItem->get();
    }

    /**
     * Cancels a reviewer assignment and the invitation it comes from. Both tables are insert-only: a cancelled
     * invitation row (same AID) is inserted, then a cancelled assignment row referring to it. All or nothing: the
     * rows are written in one transaction, the one of the caller if there is one.
     * @param Episciences_User_Assignment $assignment the current assignment of the reviewer
     * @param Episciences_User_Invitation|null $invitation null for a reviewer assigned without invitation
     * @return Episciences_User_Assignment the cancelled assignment
     * @throws Throwable the writes failed: nothing is cancelled
     */
    public static function cancelReviewerAssignment(Episciences_User_Assignment $assignment, ?Episciences_User_Invitation $invitation = null): Episciences_User_Assignment
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter() ?? throw new RuntimeException('No database adapter');

        // PDO refuses a transaction in another one: the caller's transaction is left to the caller
        $connection = $db->getConnection();
        if ($connection instanceof PDO && $connection->inTransaction()) {
            return self::insertCancelledRows($assignment, $invitation);
        }

        $db->beginTransaction();

        try {
            $cancelledAssignment = self::insertCancelledRows($assignment, $invitation);
            $db->commit();
        } catch (Throwable $e) {
            $db->rollBack();
            throw $e;
        }

        return $cancelledAssignment;
    }

    /**
     * @throws Zend_Db_Adapter_Exception
     */
    private static function insertCancelledRows(Episciences_User_Assignment $assignment, ?Episciences_User_Invitation $invitation): Episciences_User_Assignment
    {
        if ($invitation !== null) {
            $invitation->setStatus(Episciences_User_Invitation::STATUS_CANCELLED);
            $invitation->save();
        }

        $params = [
            'itemid' => $assignment->getItemid(),
            'item' => Episciences_User_Assignment::ITEM_PAPER,
            'roleid' => Episciences_User_Assignment::ROLE_REVIEWER,
            'status' => Episciences_User_Assignment::STATUS_CANCELLED,
            'tmp_user' => $assignment->isTmp_user(),
            'rvid' => $assignment->getRvid()
        ];

        /** @var Episciences_User_Assignment $cancelledAssignment */
        $cancelledAssignment = Episciences_UsersManager::unassign($assignment->getUid(), $params)[0];

        if ($invitation !== null) {
            $cancelledAssignment->setInvitation_id($invitation->getId());
            $cancelledAssignment->save();
        }

        return $cancelledAssignment;
    }

    /**
     * Met à jour l'UID de l'utilisateur
     * @param int $oldUid : l'UID à supprimer
     * @param int $newUid : Nouvel UID
     * @return int : le nombre de lignes affectées
     * @throws Zend_Db_Adapter_Exception
     */

    public static function updateUid(int $oldUid = 0, int $newUid = 0)
    {

        if ($oldUid === 0 || $newUid === 0) {
            return 0;
        }
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $data['UID'] = $newUid;
        $where['UID = ?'] = $oldUid;
        $affected = $db->update(T_ASSIGNMENTS, $data, $where);
        if ($affected > 0) {
            self::getCachePool()->clear();
        }
        return $affected;
    }

    /**
     * Retourne toutes les assignations
     * @param $params
     * @return array|bool
     */
    public static function findAll($params)
    {
        $cachePool = self::getCachePool();
        $cacheKey = 'assignments_findall_' . md5(serialize($params));
        $cacheItem = $cachePool->getItem($cacheKey);

        if (!$cacheItem->isHit()) {
            $sql = self::findQuery($params, $db = Zend_Db_Table_Abstract::getDefaultAdapter());

            if ($sql === null) {
                $result = false;
            } else {
                /** @var Episciences_User_Assignment[] $result */
                $result = [];
                foreach ($db->fetchAll($sql) as $value) {
                    $result[] = new Episciences_User_Assignment($value);
                }
            }

            $cacheItem->set($result);
            $cachePool->save($cacheItem);
        }

        return $cacheItem->get();
    }

    /**
     * @param array $params
     * @param Zend_Db_Adapter_Abstract $db
     * @return Zend_Db_Select|null
     */
    private static function findQuery(array $params, Zend_Db_Adapter_Abstract $db)
    {
        if (null === $db || !is_array($params) || empty($params)) {
            return null;
        }

        $sql = $db->select()->from(T_ASSIGNMENTS, '*');

        foreach ($params as $param => $value) {
            if (is_array($value)) {
                $sql->where("$param IN (?)", $value);
            } else {
                $sql->where("$param = ?", $value);
            }

        }

        $sql->order('ID DESC');

        return $sql;
    }

    /**
     * Delete assignments by ID or by criteria
     *
     * Usage examples:
     *   - By ID: removeAssignment(123)
     *   - By criteria: removeAssignment([
     *       'ITEM = ?' => Episciences_User_Assignment::ITEM_SECTION,
     *       'ITEMID = ?' => 5,
     *       'RVID = ?' => 3
     *     ])
     *
     * @param int|array $criteria Assignment ID (int) or WHERE conditions (array)
     * @return bool true if at least one row was deleted, false otherwise
     */
    public static function removeAssignment(int|array $criteria): bool
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();

        // Delete by assignment ID
        if (is_int($criteria)) {
            if ($criteria < 1) {
                return false;
            }
            $where = ['ID = ?' => $criteria];
        } else {
            // Delete by criteria (e.g., item type, item ID, review ID)
            if (empty($criteria)) {
                return false;
            }
            $where = $criteria;
        }

        $affected = $db->delete(T_ASSIGNMENTS, $where) > 0;
        if ($affected) {
            self::getCachePool()->clear();
        }
        return $affected;
    }

    /**
     * Whether the reviewer of this assignment has a newer assignment on the same paper, outside the rows of the same
     * invitation (answers add rows to an invitation): they were re-invited, or a review was entered on their behalf.
     * The status of a reviewer is read from their latest assignment (@see Episciences_PapersManager::getReviewers()):
     * removing the reviewer from an older invitation would cancel the newer one.
     * A newer pending assignment counts only once its invitation is saved: the re-invitation saves the pending row
     * before its invitation, and a failed save leaves a pending row that no page shows
     * (@see Episciences_PapersManager::getInvitations()). An active assignment without invitation (review entered on
     * behalf of the reviewer) counts.
     */
    public static function hasNewerReviewerAssignment(int $assignmentId): bool
    {
        if ($assignmentId < 1) {
            return false;
        }

        $db = Zend_Db_Table_Abstract::getDefaultAdapter();

        $select = $db->select()
            ->from(['a' => T_ASSIGNMENTS], [])
            ->join(
                ['later' => T_ASSIGNMENTS],
                'later.RVID = a.RVID AND later.ITEMID = a.ITEMID AND later.ITEM = a.ITEM AND later.ROLEID = a.ROLEID'
                . ' AND later.UID = a.UID AND later.TMP_USER = a.TMP_USER AND later.ID > a.ID',
                [new Zend_Db_Expr('1')]
            )
            ->joinLeft(['invitation' => T_USER_INVITATIONS], 'invitation.ID = a.INVITATION_ID', [])
            ->joinLeft(['later_invitation' => T_USER_INVITATIONS], 'later_invitation.ID = later.INVITATION_ID', [])
            ->where('a.ID = ?', $assignmentId)
            ->where('a.ROLEID = ?', Episciences_User_Assignment::ROLE_REVIEWER)
            ->where('invitation.AID IS NULL OR later_invitation.AID IS NULL OR later_invitation.AID <> invitation.AID')
            ->where('later.STATUS <> ? OR later_invitation.ID IS NOT NULL', Episciences_User_Assignment::STATUS_PENDING)
            ->limit(1);

        return $db->fetchOne($select) !== false;
    }

    public static function reassignPaperCoAuthors(array $coAuthors, $newPaper) {
        if (!empty($coAuthors)) {
            foreach ($coAuthors as $coAuthor) {
                /** @var Episciences_User $coAuthor */
                /** @var Episciences_Paper $newPaper */
                $assignment = new Episciences_User_Assignment();
                // Not the RVID constant: it is not defined in CLI (COAR Notify inbox)
                $assignment->setRvid($newPaper->getRvid());
                $assignment->setItemid($newPaper->getDocid());
                $assignment->setItem('paper');
                $assignment->setUid($coAuthor->getUid());
                $assignment->setRoleid(Episciences_Acl::ROLE_CO_AUTHOR);
                $assignment->setStatus(Episciences_User_Assignment::STATUS_ACTIVE);
                $assignment->save();
            }
        }
    }

}
