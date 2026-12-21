<?php

declare(strict_types=1);

namespace Episciences\Tca\Submission;

use Episciences\Tca\Repository\DefaultDbAdapter;
use Episciences\Tca\Request\JournalOwner;
use Episciences_Acl;
use Zend_Db_Adapter_Abstract;

/**
 * Chief editors of a given journal, with their public name and email (spec §4.4.1: group_context.owners).
 *
 * Episciences_Review::getChiefEditors() reads those of the "current journal" of a web request; the worker serves every
 * journal, so the journal is a parameter here.
 */
final readonly class ChiefEditorDirectory
{
    public function __construct(private ?Zend_Db_Adapter_Abstract $db = null)
    {
    }

    /** @return list<JournalOwner> valid accounts only, by UID */
    public function forJournal(int $rvId): array
    {
        $db = $this->db ?? DefaultDbAdapter::adapter();
        $select = $db->select()
            ->from(['u' => T_USERS], ['UID', 'FIRSTNAME', 'LASTNAME', 'EMAIL'])
            ->join(['r' => T_USER_ROLES], 'r.UID = u.UID', [])
            ->where('r.RVID = ?', $rvId)
            ->where('r.ROLEID = ?', Episciences_Acl::ROLE_CHIEF_EDITOR)
            ->where('u.IS_VALID = 1')
            ->order('u.UID ASC');

        return array_values(array_map(
            static fn(array $row): JournalOwner => new JournalOwner(
                (int)$row['UID'],
                (string)($row['FIRSTNAME'] ?? ''),
                (string)$row['LASTNAME'],
                (string)$row['EMAIL']
            ),
            $db->fetchAll($select)
        ));
    }
}
