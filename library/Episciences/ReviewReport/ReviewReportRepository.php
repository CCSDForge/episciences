<?php

declare(strict_types=1);

namespace Episciences\ReviewReport;

use Episciences\Hal\Sword\HalId;
use InvalidArgumentException;
use RuntimeException;
use Zend_Db_Adapter_Abstract;
use Zend_Db_Expr;
use Zend_Db_Statement_Exception;
use Zend_Db_Table_Abstract;

/**
 * Review reports of the papers (table review_reports), one per paper.
 *
 * Every change of status names the status it starts from: when two requests race, only one of them changes the row.
 */
final readonly class ReviewReportRepository
{
    private const int MAX_ERROR_LENGTH = 2000;

    /** Seconds after which a report still held by a request, whose process has stopped, is released */
    private const int CLAIM_DURATION = 3600;

    private Zend_Db_Adapter_Abstract $db;

    public function __construct(?Zend_Db_Adapter_Abstract $db = null)
    {
        $this->db = $db ?? Zend_Db_Table_Abstract::getDefaultAdapter()
            ?? throw new RuntimeException('No database adapter');
    }

    public function findByPaperId(int $paperId): ?ReviewReport
    {
        $row = $this->db->fetchRow($this->db->select()->from(T_REVIEW_REPORTS)->where('paperid = ?', $paperId));

        return is_array($row) ? ReviewReport::fromRow($row) : null;
    }

    /**
     * Create the report of a paper and hold it for its deposit, with its DOI
     *
     * @return ReviewReport|null null when the paper already has a report
     */
    public function reserve(int $paperId, int $rvid, string $doi, ReportDraft $draft): ?ReviewReport
    {
        try {
            $this->db->insert(T_REVIEW_REPORTS, [
                'paperid' => $paperId,
                'rvid' => $rvid,
                'doi' => $doi,
                'doi_status' => DoiStatus::Assigned->value,
                'origin' => ReportOrigin::Deposit->value,
                'date_created' => new Zend_Db_Expr('NOW()'),
            ] + self::depositingValues($draft));
        } catch (Zend_Db_Statement_Exception $e) {
            if ((int)$e->getCode() === DUPLICATE_ENTRY_SQLSTATE) {
                return null;
            }

            throw $e;
        }

        return $this->findByPaperId($paperId);
    }

    /**
     * Hold an existing report for a new deposit. The HAL document is kept only when the deposit updates it.
     *
     * @return ReviewReport|null null when another request changed the report meanwhile
     */
    public function claim(ReviewReport $report, ReportDraft $draft): ?ReviewReport
    {
        if (!$report->halStatus->isDepositable()) {
            throw new InvalidArgumentException('This report cannot be deposited again');
        }

        $values = self::depositingValues($draft);

        if (!$report->halStatus->updatesHalDocument()) {
            $values += ['hal_id' => null, 'hal_version' => null, 'hal_comment' => null];
        }

        return $this->transition($report->id, $report->halStatus, $values) ? $this->findByPaperId($report->paperId) : null;
    }

    public function markSubmitted(int $id, HalId $document): bool
    {
        return $this->transition($id, HalStatus::Depositing, [
            'hal_status' => HalStatus::Submitted->value,
            'hal_comment' => null,
            'last_error' => null,
            'claimed_at' => null,
            'date_deposited' => new Zend_Db_Expr('NOW()'),
        ] + self::documentValues($document));
    }

    /**
     * End a deposit that did not succeed
     *
     * @param HalStatus $status where the report goes back to
     * @param HalId|null $duplicate document HAL already holds with this title
     */
    public function markNotDeposited(int $id, HalStatus $status, string $error, ?HalId $duplicate = null): bool
    {
        $values = $duplicate === null ? [] : [
            'metadata' => new Zend_Db_Expr($this->db->quoteInto(
                sprintf("JSON_SET(metadata, '$.%s', ?)", DepositService::DUPLICATE_KEY),
                $duplicate->toString()
            )),
        ];

        return $this->transition($id, HalStatus::Depositing, $values + [
            'hal_status' => $status->value,
            'last_error' => mb_substr($error, 0, self::MAX_ERROR_LENGTH),
            'claimed_at' => null,
        ]);
    }

    /**
     * Tie a report whose deposit has no known answer to the document found in HAL
     */
    public function attach(int $id, HalId $document, HalStatus $status, string $comment): bool
    {
        return $this->transition($id, HalStatus::Failed, [
            'hal_status' => $status->value,
            'hal_comment' => $comment === '' ? null : $comment,
            'last_error' => null,
            'date_deposited' => new Zend_Db_Expr('NOW()'),
        ] + self::documentValues($document));
    }

    /**
     * Journals (RVID) with reports that still have something to wait for
     *
     * @return list<int>
     */
    public function findJournalIdsInProgress(): array
    {
        $select = $this->db->select()->distinct()->from(T_REVIEW_REPORTS, ['rvid'])
            ->where('hal_status IN (?)', [HalStatus::Depositing->value, HalStatus::Submitted->value, HalStatus::ChangesRequested->value])
            ->orWhere(sprintf("hal_status = '%s' AND doi_status = '%s'", HalStatus::Online->value, DoiStatus::Assigned->value))
            ->orWhere('doi_status = ?', DoiStatus::Requested->value)
            ->orWhere(sprintf("doi_status = '%s' AND relation_status = '%s'", DoiStatus::Public->value, RelationStatus::Pending->value));

        return array_map(static fn(mixed $rvid): int => is_numeric($rvid) ? (int)$rvid : 0, array_values($this->db->fetchCol($select)));
    }

    /**
     * Reports whose status in HAL may change: waiting for the moderation or for a correction
     *
     * @return list<ReviewReport>
     */
    public function findModerated(int $rvid): array
    {
        return $this->findAll($rvid, ['hal_status IN (?)' => [HalStatus::Submitted->value, HalStatus::ChangesRequested->value]]);
    }

    /**
     * Reports whose deposit started long ago and never ended
     *
     * @return list<ReviewReport>
     */
    public function findInterruptedDeposits(int $rvid): array
    {
        return $this->findAll($rvid, ['hal_status = ?' => HalStatus::Depositing->value, self::expiredClaim() => null]);
    }

    /**
     * @return list<ReviewReport> online in HAL, with a DOI unknown to Crossref
     */
    public function findToRegister(int $rvid): array
    {
        return $this->findAll($rvid, ['hal_status = ?' => HalStatus::Online->value, 'doi_status = ?' => DoiStatus::Assigned->value]);
    }

    /**
     * @return list<ReviewReport> whose DOI waits for the answer of Crossref
     */
    public function findRegistering(int $rvid): array
    {
        return $this->findAll($rvid, ['doi_status = ?' => DoiStatus::Requested->value]);
    }

    /**
     * @return list<ReviewReport> with a registered DOI that the paper does not mention yet
     */
    public function findWithoutRelation(int $rvid): array
    {
        return $this->findAll($rvid, [
            'doi_status = ?' => DoiStatus::Public->value,
            'relation_status = ?' => RelationStatus::Pending->value,
        ]);
    }

    /**
     * Whether a HAL document is the review report of the paper, with a registered DOI
     *
     * @param int $docId any version of the paper
     */
    public function isRegisteredReport(int $docId, string $halId): bool
    {
        $select = $this->db->select()
            ->from(['r' => T_REVIEW_REPORTS], ['id'])
            ->join(['p' => T_PAPERS], 'p.PAPERID = r.paperid', [])
            ->where('p.DOCID = ?', $docId)
            ->where('r.hal_id = ?', $halId)
            ->where('r.doi_status = ?', DoiStatus::Public->value);

        return $this->db->fetchOne($select) !== false;
    }

    /**
     * Record the decision of the HAL moderators
     *
     * @return bool false when another request changed the report meanwhile
     */
    public function recordModeration(ReviewReport $report, HalStatus $status, string $comment): bool
    {
        return $this->transition($report->id, $report->halStatus, [
            'hal_status' => $status->value,
            'hal_comment' => $comment === '' ? null : $comment,
            'last_error' => null,
        ] + ($status === HalStatus::Online ? ['date_online' => new Zend_Db_Expr('NOW()')] : []));
    }

    /**
     * Hold the DOI for its registration, so that it is sent to Crossref once
     */
    public function claimDoi(int $id): bool
    {
        return $this->doiTransition($id, DoiStatus::Assigned, DoiStatus::Requested, ['claimed_at' => new Zend_Db_Expr('NOW()')]);
    }

    /**
     * Whether the registration started long enough ago for Crossref to know it
     */
    public function isDoiClaimExpired(int $id): bool
    {
        return $this->db->fetchOne(
            $this->db->select()->from(T_REVIEW_REPORTS, ['id'])->where('id = ?', $id)->where(self::expiredClaim())
        ) !== false;
    }

    /**
     * Give back a DOI that did not reach Crossref: it is sent again
     */
    public function releaseDoi(int $id): bool
    {
        return $this->doiTransition($id, DoiStatus::Requested, DoiStatus::Assigned, ['claimed_at' => null]);
    }

    public function markDoiPublic(int $id): bool
    {
        return $this->doiTransition($id, DoiStatus::Requested, DoiStatus::Public, ['claimed_at' => null, 'last_error' => null]);
    }

    /**
     * The DOI is not sent again until a user asks for it: see retryDoi()
     */
    public function markDoiFailed(int $id, string $error): bool
    {
        return $this->doiTransition($id, DoiStatus::Requested, DoiStatus::Failed, [
            'claimed_at' => null,
            'last_error' => mb_substr($error, 0, self::MAX_ERROR_LENGTH),
        ]);
    }

    /**
     * Have a refused DOI sent again
     */
    public function retryDoi(int $id): bool
    {
        return $this->doiTransition($id, DoiStatus::Failed, DoiStatus::Assigned, ['last_error' => null]);
    }

    public function markRelationDone(int $id): bool
    {
        return $this->db->update(
            T_REVIEW_REPORTS,
            ['relation_status' => RelationStatus::Done->value],
            ['id = ?' => $id, 'relation_status = ?' => RelationStatus::Pending->value]
        ) === 1;
    }

    /**
     * Give the reports of a merged account to the kept one
     *
     * @return int number of reports changed
     */
    public function updateUid(int $oldUid, int $newUid): int
    {
        if ($oldUid < 1 || $newUid < 1) {
            return 0;
        }

        return $this->db->update(T_REVIEW_REPORTS, ['uid' => $newUid], ['uid = ?' => $oldUid]);
    }

    /**
     * @param array<string, mixed> $conditions values by condition, null for a condition without value
     * @return list<ReviewReport>
     */
    private function findAll(int $rvid, array $conditions): array
    {
        $select = $this->db->select()->from(T_REVIEW_REPORTS)->where('rvid = ?', $rvid)->order('id ASC');

        foreach ($conditions as $condition => $value) {
            $select->where($condition, $value);
        }

        return array_map(
            static fn(mixed $row): ReviewReport => ReviewReport::fromRow(is_array($row) ? $row : []),
            array_values($this->db->fetchAll($select))
        );
    }

    /**
     * Compared by the database, whose time zone may differ from the one of PHP
     */
    private static function expiredClaim(): string
    {
        return sprintf('(claimed_at IS NULL OR claimed_at <= NOW() - INTERVAL %d SECOND)', self::CLAIM_DURATION);
    }

    /**
     * @param array<string, mixed> $values
     */
    private function doiTransition(int $id, DoiStatus $from, DoiStatus $to, array $values): bool
    {
        return $this->db->update(
            T_REVIEW_REPORTS,
            ['doi_status' => $to->value] + $values,
            ['id = ?' => $id, 'doi_status = ?' => $from->value]
        ) === 1;
    }

    /**
     * @param array<string, mixed> $values
     */
    private function transition(int $id, HalStatus $from, array $values): bool
    {
        return $this->db->update(
            T_REVIEW_REPORTS,
            $values,
            ['id = ?' => $id, 'hal_status = ?' => $from->value]
        ) === 1;
    }

    /**
     * @return array<string, mixed>
     */
    private static function depositingValues(ReportDraft $draft): array
    {
        return [
            'docid' => $draft->docId,
            'uid' => $draft->uid,
            'hal_status' => HalStatus::Depositing->value,
            'last_error' => null,
            'metadata' => json_encode($draft->metadata, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'consents' => json_encode($draft->consents, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'file_name' => $draft->fileName,
            'report_date' => $draft->reportDate,
            'claimed_at' => new Zend_Db_Expr('NOW()'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function documentValues(HalId $document): array
    {
        return ['hal_id' => $document->identifier, 'hal_version' => $document->version ?? 1];
    }
}
