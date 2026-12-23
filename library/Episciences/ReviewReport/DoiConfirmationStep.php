<?php

declare(strict_types=1);

namespace Episciences\ReviewReport;

use Episciences\Api\CrossrefDiagnosticParser;
use Episciences\Api\CrossrefDiagnosticResult;
use Episciences\Api\CrossrefSubmissionApiClient;
use Episciences_Paper_Logger;
use Episciences_Review;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Reads what Crossref answered to the DOIs it was sent
 */
final readonly class DoiConfirmationStep implements ProcessingStep
{
    /** Batch status of a file Crossref never received */
    private const string UNKNOWN_SUBMISSION = 'unknown_submission';

    /** The DOI is registered, with a remark */
    private const string WARNING = 'Warning';

    public function __construct(
        private ReviewReportRepository $repository,
        private CrossrefSubmissionApiClient $crossref,
        private LoggerInterface $logger,
        private CrossrefDiagnosticParser $parser = new CrossrefDiagnosticParser(),
    ) {
    }

    #[\Override]
    public function pending(int $rvid): array
    {
        return $this->repository->findRegistering($rvid);
    }

    #[\Override]
    public function process(ReviewReport $report, Episciences_Review $journal, bool $dryRun): bool
    {
        $answer = $this->crossref->fetchStatus(DoiRegistrationStep::fileName($journal->getCode(), $report->paperId), $dryRun);
        $result = $answer === null ? null : $this->parser->parse($answer, $report->doi);

        if ($result === null) {
            throw new RuntimeException('the Crossref status could not be read');
        }

        if ($result->batchStatus === self::UNKNOWN_SUBMISSION) {
            return $this->sendAgain($report, $dryRun);
        }

        if (!$result->isCompleted()) {
            return true;
        }

        return $result->isSuccess() || ($result->doiFound && $result->doiStatus === self::WARNING)
            ? $this->confirm($report, $result, $dryRun)
            : $this->reject($report, $result, $dryRun);
    }

    /**
     * The process stopped before Crossref received the DOI, unless it has just been sent
     */
    private function sendAgain(ReviewReport $report, bool $dryRun): bool
    {
        if (!$this->repository->isDoiClaimExpired($report->id)) {
            return true;
        }

        $this->logger->warning(sprintf('%sReview report of paper #%d: Crossref never received DOI %s, it will be sent again.', $dryRun ? '[dry-run] ' : '', $report->paperId, $report->doi));

        if (!$dryRun) {
            $this->repository->releaseDoi($report->id);
        }

        return true;
    }

    private function confirm(ReviewReport $report, CrossrefDiagnosticResult $result, bool $dryRun): bool
    {
        $this->logger->info(sprintf('%sReview report of paper #%d: DOI %s registered. %s', $dryRun ? '[dry-run] ' : '', $report->paperId, $report->doi, $result->doiMsg));

        if (!$dryRun && $this->repository->markDoiPublic($report->id)) {
            ReportLog::add($report, Episciences_Paper_Logger::CODE_REVIEW_REPORT_DOI_REGISTERED);
        }

        return true;
    }

    private function reject(ReviewReport $report, CrossrefDiagnosticResult $result, bool $dryRun): bool
    {
        $reason = $result->doiMsg === '' ? 'no reason given' : $result->doiMsg;
        $this->logger->error(sprintf('Review report of paper #%d: DOI %s rejected by Crossref: %s', $report->paperId, $report->doi, $reason));

        if (!$dryRun) {
            $this->repository->markDoiFailed($report->id, 'Crossref: ' . $reason);
        }

        return false;
    }
}
