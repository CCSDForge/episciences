<?php

declare(strict_types=1);

namespace Episciences\Crossref;

use Episciences\Api\CrossrefDiagnosticResult;
use Episciences_Paper_DoiQueue;
use Psr\Log\LoggerInterface;

/**
 * Writes the outcome of a Crossref submission check (doi:manage --check) to doi_queue.
 *
 * - accepted deposit: the DOI becomes public and the last error is cleared;
 * - rejected deposit: a first registration becomes "failed", a metadata update "update-failed";
 *   the Crossref message is kept in last_error and last_deposit_hash is cleared, so that the
 *   same metadata can be sent again (Crossref does not hold them). A rejection is logged as an
 *   error, also in dry-run mode: it needs a fix (see isRejection());
 * - batch not processed yet, DOI missing from the answer or any other record status: unchanged.
 *
 * Only a check confirms a deposit: the status moves from the one read, never over a status
 * changed by another process in the meantime.
 */
final class DoiCheckRecorder
{
    private const string CROSSREF_FAILURE = 'Failure';
    /** last_error is a TEXT column. */
    private const int MAX_ERROR_BYTES = 65535;

    public function __construct(
        private readonly DoiDepositRepository $repository,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Whether a status returned by record() means that Crossref rejected the deposit.
     */
    public static function isRejection(?string $recordedStatus): bool
    {
        return in_array(
            $recordedStatus,
            [Episciences_Paper_DoiQueue::STATUS_FAILED, Episciences_Paper_DoiQueue::STATUS_UPDATE_FAILED],
            true
        );
    }

    /**
     * @return string|false|null the status written (or that would be written in dry-run mode), null when
     *         unchanged, false when the change could not be saved (database error, status changed meanwhile)
     */
    public function record(int $paperId, string $doi, string $currentStatus, CrossrefDiagnosticResult $result, bool $dryRun): string|false|null
    {
        if (!$result->isCompleted()) {
            $this->logger->info(sprintf('Paper #%d: batch not yet processed by Crossref, will retry on next --check.', $paperId));
            return null;
        }

        if (!$result->doiFound) {
            $this->logger->warning(sprintf('Paper #%d: DOI %s not found in the Crossref answer, status "%s" unchanged.', $paperId, $doi, $currentStatus));
            return null;
        }

        $this->logger->info(sprintf('Paper #%d DOI %s: %s - %s', $paperId, $doi, $result->doiStatus, $result->doiMsg));

        $change = $this->statusChange($currentStatus, $result);
        if ($change === null) {
            $this->logger->warning(sprintf('Paper #%d: Crossref record status "%s", DOI status "%s" unchanged.', $paperId, $result->doiStatus, $currentStatus));
            return null;
        }

        [$toStatus, $tracking] = $change;

        if ($dryRun) {
            $this->logStatusChange($paperId, $toStatus, $result, true);
            return $toStatus;
        }

        if (!$this->repository->transitionStatus($paperId, $currentStatus, $toStatus, $tracking)) {
            $this->logger->error(sprintf('Paper #%d: DOI status "%s" -> "%s" not saved (changed by another process?).', $paperId, $currentStatus, $toStatus));
            return false;
        }

        $this->logStatusChange($paperId, $toStatus, $result);

        return $toStatus;
    }

    /**
     * @return array{string, array{last_error?: string|null, last_deposit_hash?: string|null}}|null
     */
    private function statusChange(string $currentStatus, CrossrefDiagnosticResult $result): ?array
    {
        if ($result->isSuccess()) {
            return [Episciences_Paper_DoiQueue::STATUS_PUBLIC, ['last_error' => null]];
        }

        $failedStatus = match ($currentStatus) {
            Episciences_Paper_DoiQueue::STATUS_REQUESTED => Episciences_Paper_DoiQueue::STATUS_FAILED,
            Episciences_Paper_DoiQueue::STATUS_UPDATE_PENDING => Episciences_Paper_DoiQueue::STATUS_UPDATE_FAILED,
            default => null,
        };

        if ($result->doiStatus !== self::CROSSREF_FAILURE || $failedStatus === null) {
            return null;
        }

        return [$failedStatus, [
            'last_error' => mb_strcut($result->doiMsg, 0, self::MAX_ERROR_BYTES, 'UTF-8'),
            'last_deposit_hash' => null,
        ]];
    }

    private function logStatusChange(int $paperId, string $toStatus, CrossrefDiagnosticResult $result, bool $dryRun = false): void
    {
        $prefix = $dryRun ? '[dry-run] ' : '';
        $change = $dryRun ? 'would become' : 'is now';

        if (!self::isRejection($toStatus)) {
            $this->logger->info(sprintf('%sPaper #%d: DOI status %s %s.', $prefix, $paperId, $change, $toStatus));
            return;
        }

        // A rejected deposit needs a fix (metadata, DOI): an error, visible with --quiet.
        $this->logger->error(sprintf('%sPaper #%d: deposit rejected by Crossref, DOI status %s %s: %s', $prefix, $paperId, $change, $toStatus, $result->doiMsg));
    }
}
