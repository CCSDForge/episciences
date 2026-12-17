<?php

declare(strict_types=1);

namespace Episciences\User;

/**
 * Outcome of an e-mail address change request or confirmation (see EmailChangeService)
 */
enum EmailChangeStatus
{
    /** Request: the confirmation link was sent to the new address */
    case LINK_SENT;

    /** Request: a link was sent a moment ago, a new one is not sent yet */
    case TOO_SOON;

    /** Request or confirmation: the link could not be sent, or the account could not be saved */
    case FAILED;

    /** Confirmation: the account now has the new address */
    case CHANGED;

    /** Confirmation: unknown, expired or already used link */
    case INVALID_LINK;

    /** Confirmation: another account has taken the new address in the meantime */
    case ADDRESS_TAKEN;

    /** Cancellation: the pending change was cancelled from the current address */
    case CANCELLED;
}
