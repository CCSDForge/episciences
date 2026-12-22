<?php

declare(strict_types=1);

namespace Episciences\Crossref;

use Episciences_Paper_DoiQueue;

/**
 * Kind of Crossref deposit sent for a paper.
 *
 * A registration creates the DOI at Crossref, which is billed and cannot be undone;
 * a registration retry sends again a registration Crossref rejected (the DOI was not
 * created), on the operator's request only; an update re-sends the metadata of a DOI
 * that is already registered (free).
 */
enum DoiDepositOperation: string
{
    case Registration = 'registration';
    case RegistrationRetry = 'registration-retry';
    case Update = 'update';

    /**
     * Operation that sends again the deposit of a paper whose last deposit Crossref rejected,
     * or null when the status is not a failure status.
     */
    public static function retryOf(string $queueStatus): ?self
    {
        return match ($queueStatus) {
            Episciences_Paper_DoiQueue::STATUS_FAILED => self::RegistrationRetry,
            Episciences_Paper_DoiQueue::STATUS_UPDATE_FAILED => self::Update,
            default => null,
        };
    }

    /**
     * doi_queue statuses from which this operation may be sent.
     *
     * @return list<string>
     */
    public function allowedQueueStatuses(): array
    {
        return match ($this) {
            self::Registration => [Episciences_Paper_DoiQueue::STATUS_ASSIGNED],
            self::RegistrationRetry => [Episciences_Paper_DoiQueue::STATUS_FAILED],
            self::Update => [
                Episciences_Paper_DoiQueue::STATUS_PUBLIC,
                Episciences_Paper_DoiQueue::STATUS_UPDATE_PENDING,
                Episciences_Paper_DoiQueue::STATUS_UPDATE_FAILED,
            ],
        };
    }

    /** doi_queue status written once Crossref has accepted the deposit for processing. */
    public function submittedQueueStatus(): string
    {
        return match ($this) {
            self::Registration, self::RegistrationRetry => Episciences_Paper_DoiQueue::STATUS_REQUESTED,
            self::Update => Episciences_Paper_DoiQueue::STATUS_UPDATE_PENDING,
        };
    }
}
