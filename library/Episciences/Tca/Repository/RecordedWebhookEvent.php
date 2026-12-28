<?php

declare(strict_types=1);

namespace Episciences\Tca\Repository;

/**
 * Outcome of WebhookEventRepository::record().
 */
final readonly class RecordedWebhookEvent
{
    /**
     * @param bool $isNew false when the same body was already received (re-sent event)
     * @param WebhookEventStatus $status status of the stored event; a re-sent event still RECEIVED was never handed
     *                                   to the queue (its first delivery failed there), and must be dispatched
     */
    public function __construct(
        public int $id,
        public bool $isNew,
        public WebhookEventStatus $status
    ) {
    }

    /** Whether the event must be handed to the queue: new, or re-sent after its first delivery failed to queue it. */
    public function needsDispatch(): bool
    {
        return $this->status === WebhookEventStatus::RECEIVED;
    }
}
