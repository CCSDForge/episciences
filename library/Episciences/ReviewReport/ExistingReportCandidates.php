<?php

declare(strict_types=1);

namespace Episciences\ReviewReport;

use Episciences\Hal\Sword\HalId;
use Episciences_Paper;
use RuntimeException;
use Zend_Db_Adapter_Abstract;
use Zend_Db_Table_Abstract;

/**
 * Published papers whose linked data mention a review report in HAL, and that have no report in Episciences
 */
final readonly class ExistingReportCandidates
{
    private Zend_Db_Adapter_Abstract $db;

    public function __construct(?Zend_Db_Adapter_Abstract $db = null)
    {
        $this->db = $db ?? Zend_Db_Table_Abstract::getDefaultAdapter()
            ?? throw new RuntimeException('No database adapter');
    }

    /**
     * @param int|null $paperId null for every paper of the journal
     * @return array<int, non-empty-list<HalId>> documents by PAPERID; the relations to other platforms are left out
     */
    public function find(int $rvid, ?int $paperId = null): array
    {
        $select = $this->db->select()
            ->from(['p' => T_PAPERS], ['PAPERID'])
            ->join(['d' => T_PAPER_DATASETS], 'd.doc_id = p.DOCID', ['value'])
            ->joinLeft(['r' => T_REVIEW_REPORTS], 'r.paperid = p.PAPERID', [])
            ->where('p.RVID = ?', $rvid)
            ->where('p.STATUS = ?', Episciences_Paper::STATUS_PUBLISHED)
            ->where('d.relationship = ?', RelationStep::RELATIONSHIP)
            ->where('r.id IS NULL')
            ->order(['p.PAPERID ASC', 'd.id ASC']);

        if ($paperId !== null) {
            $select->where('p.PAPERID = ?', $paperId);
        }

        $documents = [];

        foreach ($this->db->fetchAll($select) as $row) {
            $value = is_array($row) && is_string($row['value'] ?? null) ? $row['value'] : '';
            $document = HalId::tryParse($value) ?? HalId::findInUrl($value);
            $id = is_array($row) && is_numeric($row['PAPERID'] ?? null) ? (int)$row['PAPERID'] : 0;

            if ($document !== null && $id > 0) {
                $documents[$id][$document->identifier] = $document;
            }
        }

        return array_map(array_values(...), $documents);
    }
}
