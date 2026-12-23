<?php

declare(strict_types=1);

namespace Episciences\ReviewReport;

use Episciences\Http\PositiveId;
use Episciences\ReviewReport\Hal\ReportRecord;
use Episciences_Paper;
use Episciences_Paper_Logger;
use Episciences_Review;
use InvalidArgumentException;

/**
 * Makes a document already online in HAL the review report of a paper: review-reports:process then registers its DOI.
 * The eligibility of the paper is checked by the caller (see EligibilityPolicy).
 */
final readonly class ExistingReportImporter
{
    /** Key of review_reports.metadata: false when only a user tells that the document is the report of the paper */
    public const string RECOGNIZED_KEY = 'isRecognized';

    public function __construct(private ReviewReportRepository $repository)
    {
    }

    /**
     * @param list<ReportAuthor> $authors
     * @param list<array<string, mixed>> $consents
     * @param int|null $uid user who recognized the report, null for the command
     * @return bool false when the paper already has a report, or the document already is the report of a paper
     * @throws InvalidArgumentException when the DOI of the report cannot be built
     */
    public function import(Episciences_Paper $paper, Episciences_Review $journal, ReportRecord $record, array $authors, array $consents = [], ?int $uid = null): bool
    {
        $paperDoi = $paper->getDoi();
        $doi = ReportDoi::forPaper(is_string($paperDoi) ? $paperDoi : '', $journal->getDoiSettings()->getDoiPrefix());

        if ($this->repository->isUsed($record->document)) {
            return false;
        }

        $report = $this->repository->addExisting(
            (int)$paper->getPaperid(),
            PositiveId::from($paper->getDocid()) ?? throw new InvalidArgumentException('The paper has no version'),
            $journal->getRvid(),
            $doi,
            $record,
            [self::RECOGNIZED_KEY => self::isRecognized($record, $paper)] + $record->toArray($authors),
            $consents
        );

        if ($report === null) {
            return false;
        }

        ReportLog::add($report, Episciences_Paper_Logger::CODE_REVIEW_REPORT_DEPOSITED, ['attached' => true, 'consents' => $consents], null, $uid);

        return true;
    }

    private static function isRecognized(ReportRecord $record, Episciences_Paper $paper): bool
    {
        $issues = ExistingReportCheck::issues($record, self::titles($paper));

        return array_intersect(array_column($issues, 'name'), [ExistingReportIssue::OtherTitle->name, ExistingReportIssue::OtherType->name]) === [];
    }

    /**
     * @return list<string> title of the paper in each language
     */
    public static function titles(Episciences_Paper $paper): array
    {
        return array_values(array_filter($paper->getAllTitles() ?? [], is_string(...)));
    }
}
