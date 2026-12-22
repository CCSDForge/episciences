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
