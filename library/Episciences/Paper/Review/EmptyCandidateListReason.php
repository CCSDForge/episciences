<?php

declare(strict_types=1);

namespace Episciences\Paper\Review;

/**
 * Why an account search of the reviewer invitation offers no account although accounts were found
 */
enum EmptyCandidateListReason
{
    /** Some accounts are offered, or none was found */
    case None;

    /** One of the accounts found submitted the paper */
    case PaperOwner;

    /** The accounts found may not review the paper (co-author, declared conflict of interest...) */
    case Ineligible;

    /** The accounts found are already invited to review the paper, or are not to be invited */
    case AlreadyInvited;
}
