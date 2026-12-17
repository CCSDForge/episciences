<?php

declare(strict_types=1);

namespace Episciences\Crossref;

use Episciences_Paper;
use Episciences_Paper_DoiQueue;

/**
 * Data read and written by DoiUpdater, read again from the database right before
 * each deposit (never trusted from a list loaded earlier).
 */
interface DoiDepositRepository
{
    /**
     * Takes the deposit lock of the paper without waiting: only one process may read, send
     * and record a deposit of a given paper at a time.
     *
     * @return bool false when another process holds the lock (or it could not be taken)
     */
    public function acquireDepositLock(int $paperId): bool;

    public function releaseDepositLock(int $paperId): void;

    public function findDoiQueue(int $paperId): ?Episciences_Paper_DoiQueue;

    /** The version of the paper whose status is "published", or null when there is none. */
    public function findPublishedVersion(int $paperId): ?Episciences_Paper;

    /**
     * Moves the DOI status of the paper from $fromStatus to $toStatus, only if it still is
     * $fromStatus: a status changed by another process in the meantime is never overwritten.
     *
     * @param array{last_error?: string|null, last_deposit_hash?: string|null} $tracking
     *        tracking columns written with the status (a missing key leaves the column unchanged)
     * @return bool true when the paper now has $toStatus
     */
    public function transitionStatus(int $paperId, string $fromStatus, string $toStatus, array $tracking = []): bool;

    /** @param array<string, string> $detail */
    public function logDeposit(Episciences_Paper $publishedVersion, array $detail): void;
}
