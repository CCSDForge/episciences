<?php

declare(strict_types=1);

namespace Episciences\Crossref;

use Episciences_Paper_DoiQueue;

/**
 * Kind of Crossref deposit sent for a paper.
 *
 * A registration creates the DOI at Crossref, which is billed and cannot be undone;
 * an update re-sends the metadata of a DOI that is already registered (free).
 */
enum DoiDepositOperation: string
{
    case Registration = 'registration';
    case Update = 'update';

    /**
     * doi_queue statuses from which this operation may be sent.
     *
     * @return list<string>
     */
    public function allowedQueueStatuses(): array
    {
        return match ($this) {
            self::Registration => [Episciences_Paper_DoiQueue::STATUS_ASSIGNED],
            self::Update => [
                Episciences_Paper_DoiQueue::STATUS_PUBLIC,
                Episciences_Paper_DoiQueue::STATUS_UPDATE_PENDING,
            ],
        };
    }

    /** doi_queue status written once Crossref has accepted the deposit for processing. */
    public function submittedQueueStatus(): string
    {
        return match ($this) {
            self::Registration => Episciences_Paper_DoiQueue::STATUS_REQUESTED,
            self::Update => Episciences_Paper_DoiQueue::STATUS_UPDATE_PENDING,
        };
    }
}
