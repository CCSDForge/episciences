<?php

declare(strict_types=1);

namespace Episciences\ReviewReport;

use Closure;
use Episciences\Hal\Sword\DocumentStatus;
use Episciences\Hal\Sword\StatusReport;
use Episciences\Hal\Sword\SwordClient;
use Episciences_Paper_Logger;
use Episciences_Review;
use Psr\Log\LoggerInterface;

/**
 * Follows the moderation of the reports by HAL, and releases the deposits that were interrupted
 */
final readonly class ModerationStep implements ProcessingStep
{
    private const string UNKNOWN_RESULT = "Résultat inconnu : le dépôt a été interrompu. Vérifiez dans HAL si le rapport s'y trouve avant de recommencer.";

    /**
     * @param Closure(): SwordClient $client created only when HAL is queried
     * @param Closure(ReviewReport, HalStatus, string, Episciences_Review): bool $notify tells the depositor what HAL
     *        expects, with its comment; false when the mail could not be sent
     */
    public function __construct(
        private ReviewReportRepository $repository,
        private Closure $client,
        private Closure $notify,
        private LoggerInterface $logger,
    ) {
    }

    #[\Override]
    public function pending(int $rvid): array
    {
        return array_merge($this->repository->findInterruptedDeposits($rvid), $this->repository->findModerated($rvid));
    }

    #[\Override]
    public function process(ReviewReport $report, Episciences_Review $journal, bool $dryRun): bool
    {
        if ($report->halStatus === HalStatus::Depositing) {
            return $this->releaseInterruptedDeposit($report, $dryRun);
        }

        if ($report->halDocument === null) {
            $this->logger->error(sprintf('Review report of paper #%d: no HAL identifier, its status cannot be read.', $report->paperId));

            return false;
        }

        $found = ($this->client)()->status($report->halDocument);
        $status = self::newStatus($found);

        if ($status === null || $status === $report->halStatus) {
            return true;
        }

        $this->logger->info(sprintf(
            '%sReview report of paper #%d (%s): %s -> %s',
            $dryRun ? '[dry-run] ' : '',
            $report->paperId,
            $report->halDocument->toString(),
            $report->halStatus->value,
            $status->value
        ));

        return $dryRun || $this->record($report, $status, $found->comment, $journal);
    }

    /**
     * The request that was sending the report has stopped: it may have reached HAL, so it is never sent again
     * without a user. The document of a report sent again is known: HAL tells its status.
     */
    private function releaseInterruptedDeposit(ReviewReport $report, bool $dryRun): bool
    {
        $status = $report->halDocument === null ? HalStatus::Failed : HalStatus::Submitted;
        $this->logger->warning(sprintf(
            '%sReview report of paper #%d: interrupted deposit, status set to %s.',
            $dryRun ? '[dry-run] ' : '',
            $report->paperId,
            $status->value
        ));

        if (!$dryRun) {
            $this->repository->markNotDeposited($report->id, $status, self::UNKNOWN_RESULT);
        }

        return true;
    }

    private function record(ReviewReport $report, HalStatus $status, string $comment, Episciences_Review $journal): bool
    {
        // Another request has just changed the report: the next run reads it again
        if (!$this->repository->recordModeration($report, $status, $comment)) {
            return true;
        }

        $action = match ($status) {
            HalStatus::Online => Episciences_Paper_Logger::CODE_REVIEW_REPORT_ONLINE,
            HalStatus::Refused => Episciences_Paper_Logger::CODE_REVIEW_REPORT_REFUSED,
            HalStatus::Depositing, HalStatus::Submitted, HalStatus::ChangesRequested, HalStatus::Failed => null,
        };

        if ($action !== null) {
            ReportLog::add($report, $action);
        }

        if ($status === HalStatus::Online || ($this->notify)($report, $status, $comment, $journal)) {
            return true;
        }

        $this->logger->error(sprintf('Review report of paper #%d: the depositor could not be notified (%s).', $report->paperId, $status->value));

        return false;
    }

    /**
     * @return HalStatus|null null when nothing is decided
     */
    private static function newStatus(StatusReport $found): ?HalStatus
    {
        return match ($found->status) {
            DocumentStatus::Accept, DocumentStatus::Replace => HalStatus::Online,
            DocumentStatus::Update => HalStatus::ChangesRequested,
            DocumentStatus::Delete => HalStatus::Refused,
            DocumentStatus::Verify => null,
        };
    }
}
