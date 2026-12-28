<?php

declare(strict_types=1);

namespace Episciences\Tca\Operations;

/**
 * What tca:retry did with a check.
 */
enum RetryOutcome: string
{
    /** Resumed (or still waiting for the worker): its CheckSimilarityMessage is queued again. */
    case REQUEUED = 'requeued';
    /** Resumed in a state waiting for Turnitin: Turnitin was asked at once, the polling backstop goes on. */
    case POLLED = 'polled';
    /** Blocked during the creation of its submission: may be billed already, only resumed with --force. */
    case NEEDS_MANUAL_CHECK = 'needs_manual_check';
    /** Nothing to retry: running at Turnitin, finished, or resumed meanwhile by someone else. */
    case NOTHING_TO_RETRY = 'nothing_to_retry';
}
