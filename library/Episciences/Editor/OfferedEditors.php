<?php

declare(strict_types=1);

namespace Episciences\Editor;

use Episciences\Http\PositiveId;
use Episciences_UsersManager;
use Zend_Db_Table_Abstract;

/**
 * Editors posted by the volume and section editors forms, checked against those the forms offer.
 */
final class OfferedEditors
{
    private function __construct()
    {
    }

    /**
     * Editors posted by the form: a list of user ids, none when nothing is checked.
     *
     * @return list<int>|null null when a value is not a user id
     */
    public static function submitted(mixed $submitted): ?array
    {
        if ($submitted === null || $submitted === '' || $submitted === []) {
            return [];
        }

        if (!is_array($submitted)) {
            return null;
        }

        $uids = [];
        foreach ($submitted as $value) {
            $uid = PositiveId::from($value);
            if ($uid === null) {
                return null;
            }
            $uids[$uid] = $uid;
        }

        return array_values($uids);
    }

    /**
     * Whether the users are valid accounts holding one of the roles in the journal,
     * as selected by Episciences_Review::getEditors() / getGuestEditors() for the forms.
     *
     * @param list<int> $uids
     * @param non-empty-list<string> $roles
     */
    public static function areOffered(array $uids, array $roles, int $rvid): bool
    {
        if ($uids === []) {
            return true;
        }

        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        if ($db === null) {
            return false;
        }

        $select = $db->select()
            ->distinct()
            ->from(['u' => T_USERS], ['UID'])
            ->joinUsing(T_USER_ROLES, 'UID', [])
            ->where('IS_VALID = ?', Episciences_UsersManager::VALID_USER)
            ->where('RVID = ?', $rvid)
            ->where('ROLEID IN (?)', $roles)
            ->where('u.UID IN (?)', $uids);

        return count($db->fetchCol($select)) === count($uids);
    }
}
