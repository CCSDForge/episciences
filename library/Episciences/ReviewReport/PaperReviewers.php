<?php

declare(strict_types=1);

namespace Episciences\ReviewReport;

use Episciences_User_Assignment;
use RuntimeException;
use Zend_Db_Adapter_Abstract;
use Zend_Db_Table_Abstract;

/**
 * Everyone who agreed to review a paper or wrote a report on it, in any of its versions, even if they were removed
 * since: naming one of them in the review report lifts their anonymity.
 */
final readonly class PaperReviewers
{
    /** Statuses of the assignments that were accepted; an unanswered or declined invitation is not a review */
    private const array ACCEPTED_STATUSES = [
        Episciences_User_Assignment::STATUS_ACTIVE,
        Episciences_User_Assignment::STATUS_INACTIVE,
        Episciences_User_Assignment::STATUS_CANCELLED,
    ];

    private Zend_Db_Adapter_Abstract $db;

    public function __construct(?Zend_Db_Adapter_Abstract $db = null)
    {
        $this->db = $db ?? Zend_Db_Table_Abstract::getDefaultAdapter()
            ?? throw new RuntimeException('No database adapter');
    }

    /**
     * @return list<int>
     */
    public function uids(int $paperId): array
    {
        $versions = $this->db->select()->from(T_PAPERS, ['DOCID'])->where('PAPERID = ?', $paperId);

        $assigned = $this->db->select()
            ->from(T_ASSIGNMENTS, ['UID'])
            ->where('ITEM = ?', Episciences_User_Assignment::ITEM_PAPER)
            ->where('ROLEID = ?', Episciences_User_Assignment::ROLE_REVIEWER)
            ->where('TMP_USER = ?', 0)
            ->where('STATUS IN (?)', self::ACCEPTED_STATUSES)
            ->where('ITEMID IN (?)', $versions);

        // A report may have been written by someone else on behalf of the reviewer: both are kept
        $reports = $this->db->select()
            ->from(T_REVIEWER_REPORTS, ['UID', 'ONBEHALF_UID'])
            ->where('DOCID IN (?)', $versions);

        $uids = $this->db->fetchCol($assigned);

        foreach ($this->db->fetchAll($reports) as $report) {
            $uids[] = $report['UID'];
            $uids[] = $report['ONBEHALF_UID'];
        }

        $uids = array_map(static fn(mixed $uid): int => is_numeric($uid) ? (int)$uid : 0, $uids);

        return array_values(array_unique(array_filter($uids, static fn(int $uid): bool => $uid > 0)));
    }
}
