<?php

declare(strict_types=1);

namespace Episciences\ReviewReport;

use Episciences\Api\CrossrefSubmissionApiClient;
use Episciences\Crossref\DoiDepositGuard;
use Episciences\Crossref\DoiDepositRepository;
use Episciences_Review;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Throwable;

/**
 * Sends the DOI of the reports online in HAL to Crossref, once the DOI of the paper is registered.
 * The DOI is held before it is sent: a registration is billed.
 */
final readonly class DoiRegistrationStep implements ProcessingStep
{
    public function __construct(
        private ReviewReportRepository $repository,
        private DoiDepositRepository $papers,
        private CrossrefExporter $exporter,
        private CrossrefSubmissionApiClient $crossref,
        private DoiDepositGuard $guard,
        private bool $hasCredentials,
        private LoggerInterface $logger,
    ) {
    }

    #[\Override]
    public function pending(int $rvid): array
    {
        return $this->repository->findToRegister($rvid);
    }

    #[\Override]
    public function process(ReviewReport $report, Episciences_Review $journal, bool $dryRun): bool
    {
        if (!$this->hasCredentials) {
            throw new RuntimeException('the Crossref credentials are not configured');
        }

        $paperDoiStatus = $this->papers->findDoiQueue($report->paperId)?->getDoi_status();
        $paperDoi = $this->papers->findPublishedVersion($report->paperId)?->getDoi();

        if (!is_string($paperDoi) || trim($paperDoi) === '' || !in_array($paperDoiStatus, EligibilityPolicy::REGISTERED_DOI_STATUSES, true)) {
            $this->logger->info(sprintf('Review report of paper #%d: waiting for the DOI of the paper.', $report->paperId));

            return true;
        }

        // Another process has just taken it
        if (!$dryRun && !$this->repository->claimDoi($report->id)) {
            return true;
        }

        try {
            // The roles and the consents may have changed until the DOI was taken
            $report = $this->repository->findByPaperId($report->paperId) ?? $report;
            $refusal = $this->guard->checkReviewReportDoi($journal, $report->doi, true);
            $xml = $refusal === null ? $this->exporter->export($report, $journal, trim($paperDoi)) : '';
        } catch (InvalidArgumentException $e) {
            $refusal = $e->getMessage();
            $xml = '';
        } catch (Throwable $e) {
            $this->release($report, $dryRun);
            throw $e;
        }

        return $refusal === null ? $this->send($report, $journal, $xml, $dryRun) : $this->refuse($report, $refusal, $dryRun);
    }

    /**
     * Name Crossref knows the deposit by. It differs from the files of the papers and of the volumes.
     */
    public static function fileName(string $rvcode, int $paperId): string
    {
        return sprintf('%s-review-%d.xml', $rvcode, $paperId);
    }

    private function send(ReviewReport $report, Episciences_Review $journal, string $xml, bool $dryRun): bool
    {
        try {
            $this->crossref->postMetadata($xml, self::fileName($journal->getCode(), $report->paperId), $dryRun);
        } catch (Throwable $e) {
            $this->release($report, $dryRun);
            throw $e;
        }

        $this->logger->info(sprintf('%sReview report of paper #%d: DOI %s sent to Crossref.', $dryRun ? '[dry-run] ' : '', $report->paperId, $report->doi));

        return true;
    }

    private function refuse(ReviewReport $report, string $refusal, bool $dryRun): bool
    {
        $this->logger->error(sprintf('Review report of paper #%d: DOI %s not sent to Crossref: %s', $report->paperId, $report->doi, $refusal));

        if (!$dryRun) {
            $this->repository->markDoiFailed($report->id, $refusal);
        }

        return false;
    }

    private function release(ReviewReport $report, bool $dryRun): void
    {
        if (!$dryRun) {
            $this->repository->releaseDoi($report->id);
        }
    }
}
