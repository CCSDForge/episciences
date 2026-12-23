<?php

declare(strict_types=1);

namespace Episciences\Tca\Operations;

/**
 * What polling Turnitin found for a check waiting for a webhook.
 */
enum PollOutcome: string
{
    /** Turnitin finished the step: the message the webhook would have triggered was handed over. */
    case PROGRESS = 'progress';
    /** Turnitin is still working on the step. */
    case WAITING = 'waiting';
    /** Turnitin could not be asked (outage, timeout): asked again at the next run. */
    case ERROR = 'error';
    /** Turnitin refused the request (unknown submission, rejected id): asking again will not help. */
    case REFUSED = 'refused';
}
