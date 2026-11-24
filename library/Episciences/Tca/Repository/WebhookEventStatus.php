<?php

declare(strict_types=1);

namespace Episciences\Tca\Repository;

/**
 * Processing status of a received webhook event (tca_webhook_events.status).
 */
enum WebhookEventStatus: string
{
    /** Stored and handed to the queue. */
    case RECEIVED = 'RECEIVED';
    /** Handled by the worker. */
    case PROCESSED = 'PROCESSED';
    /** Event type not consumed by the integration (unknown or not subscribed): logged and acknowledged only. */
    case IGNORED = 'IGNORED';
    /** The worker could not handle it; the polling backstop catches up. */
    case FAILED = 'FAILED';
}
