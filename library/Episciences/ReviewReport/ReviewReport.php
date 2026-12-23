<?php

declare(strict_types=1);

namespace Episciences\ReviewReport;

use Episciences\Hal\Sword\HalId;

/**
 * Review report of a published paper: its HAL document and its DOI (table review_reports)
 */
final readonly class ReviewReport
{
    /**
     * @param int|null $uid user who deposited the report, null for a report that was already in HAL
     * @param array<array-key, mixed> $metadata authors, domains, language, licence
     * @param array<array-key, mixed> $consents consents to the publication of the names of the reviewers
     */
    public function __construct(
        public int $id,
        public int $paperId,
        public int $docId,
        public int $rvid,
        public ?int $uid,
        public ?HalId $halDocument,
        public HalStatus $halStatus,
        public string $halComment,
        public string $doi,
        public DoiStatus $doiStatus,
        public string $lastError,
        public array $metadata,
        public array $consents,
        public string $fileName,
        public string $reportDate,
        public ReportOrigin $origin = ReportOrigin::Deposit,
        public RelationStatus $relationStatus = RelationStatus::Pending,
        public HalDoiStatus $halDoiStatus = HalDoiStatus::Pending,
    ) {
    }

    /**
     * HAL does not tell the part each person took: it may be corrected until Crossref knows it
     */
    public function canChangeRoles(): bool
    {
        return $this->origin === ReportOrigin::Existing
            && in_array($this->doiStatus, [DoiStatus::Assigned, DoiStatus::Failed], true);
    }

    /**
     * @param array<array-key, mixed> $row row of review_reports
     */
    public static function fromRow(array $row): self
    {
        $halId = self::text($row, 'hal_id');
        $version = self::integer($row, 'hal_version');
        $uid = self::integer($row, 'uid');

        return new self(
            self::integer($row, 'id'),
            self::integer($row, 'paperid'),
            self::integer($row, 'docid'),
            self::integer($row, 'rvid'),
            $uid === 0 ? null : $uid,
            $halId === '' ? null : new HalId($halId, $version === 0 ? null : $version),
            HalStatus::from(self::text($row, 'hal_status')),
            self::text($row, 'hal_comment'),
            self::text($row, 'doi'),
            DoiStatus::from(self::text($row, 'doi_status')),
            self::text($row, 'last_error'),
            self::json($row, 'metadata'),
            self::json($row, 'consents'),
            self::text($row, 'file_name'),
            self::text($row, 'report_date'),
            ReportOrigin::from(self::text($row, 'origin')),
            RelationStatus::from(self::text($row, 'relation_status')),
            HalDoiStatus::from(self::text($row, 'hal_doi_status')),
        );
    }

    /**
     * @param array<array-key, mixed> $row
     */
    private static function text(array $row, string $column): string
    {
        $value = $row[$column] ?? '';

        return is_scalar($value) ? (string)$value : '';
    }

    /**
     * @param array<array-key, mixed> $row
     */
    private static function integer(array $row, string $column): int
    {
        return (int)self::text($row, $column);
    }

    /**
     * @param array<array-key, mixed> $row
     * @return array<array-key, mixed>
     */
    private static function json(array $row, string $column): array
    {
        $decoded = json_decode(self::text($row, $column), true);

        return is_array($decoded) ? $decoded : [];
    }
}
