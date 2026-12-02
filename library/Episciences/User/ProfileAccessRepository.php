<?php

declare(strict_types=1);

namespace Episciences\User;

use Episciences_Acl;
use Zend_Db_Adapter_Abstract;
use Zend_Db_Expr;
use Zend_Db_Table_Abstract;

/**
 * Database side of the profile access: resolves the public identifier (UUID) of an account and
 * reads the facts ProfileAccessPolicy decides on.
 */
final class ProfileAccessRepository implements ProfileAccessFacts
{
    private readonly Zend_Db_Adapter_Abstract $db;

    public function __construct(?Zend_Db_Adapter_Abstract $db = null)
    {
        $this->db = $db ?? Zend_Db_Table_Abstract::getDefaultAdapter();
    }

    /**
     * UID of the account having this UUID, null when the UUID is malformed or unknown.
     *
     * Looked up in USER only (unique index): an account linked to the journal by a paper or an
     * assignment has no row in USER_ROLES, ProfileAccessPolicy decides afterwards.
     */
    public function findUidByUuid(mixed $uuid): ?int
    {
        if (!ProfileAccessPolicy::isWellFormedUuid($uuid)) {
            return null;
        }

        $uid = $this->db->fetchOne(
            $this->db->select()->from(T_USERS, ['UID'])->where('uuid = ?', strtolower((string)$uuid))
        );

        return is_numeric($uid) && (int)$uid > 0 ? (int)$uid : null;
    }

    public function isPublicProfile(int $uid, int $rvid): bool
    {
        $select = $this->db->select()
            ->from(T_USER_ROLES, [new Zend_Db_Expr('1')])
            ->where('UID = ?', $uid)
            ->where('RVID = ?', $rvid)
            ->where('ROLEID IN (?)', ProfileAccessPolicy::PUBLIC_ROLES)
            ->limit(1);

        return $this->db->fetchOne($select) !== false;
    }

    public function hasJournalRole(int $uid, int $rvid): bool
    {
        $select = $this->db->select()
            ->from(T_USER_ROLES, [new Zend_Db_Expr('1')])
            ->where('UID = ?', $uid)
            ->where('RVID = ?', $rvid)
            ->limit(1);

        return $this->db->fetchOne($select) !== false;
    }

    public function isJournalParticipant(int $uid, int $rvid): bool
    {
        $sql = sprintf(
            'SELECT EXISTS (SELECT 1 FROM %1$s WHERE UID = ? AND RVID = ? AND ROLEID <> ?)'
            . ' OR EXISTS (SELECT 1 FROM %2$s WHERE UID = ? AND RVID = ? AND TMP_USER = 0)'
            . ' OR EXISTS (SELECT 1 FROM %3$s WHERE UID = ? AND RVID = ?) AS PARTICIPANT',
            $this->db->quoteIdentifier(T_USER_ROLES),
            $this->db->quoteIdentifier(T_ASSIGNMENTS),
            $this->db->quoteIdentifier(T_PAPERS)
        );

        // Positional placeholders: PDO refuses a named placeholder used more than once
        $bind = [$uid, $rvid, Episciences_Acl::ROLE_MEMBER, $uid, $rvid, $uid, $rvid];

        return (int)$this->db->fetchOne($sql, $bind) === 1;
    }
}
