<?php

declare(strict_types=1);

namespace Episciences\Paper\Review;

/**
 * Why the logged user may not open the rating page of a paper, for themselves or for a reviewer.
 * The value names the rule, as written in the access log.
 */
enum RatingAccessRefusal: string
{
    /** The logged user submitted the paper or is one of its co-authors */
    case AUTHOR_OR_CO_AUTHOR = 'author_or_co_author';

    /** Without a reviewer given, the logged user must be a reviewer of the paper */
    case ASSIGNED_REVIEWER_REQUIRED = 'assigned_reviewer_required';

    /** Rating for oneself or for a reviewer needs an editorial role on the paper */
    case EDITORIAL_ROLE_REQUIRED = 'editorial_role_required';

    /** The journal rules (editors encapsulation, guest editors) do not give access to the paper */
    case PAPER_PERMISSIONS = 'paper_permissions';

    /** The logged user declared a conflict of interest with the paper */
    case CONFLICT_OF_INTEREST = 'conflict_of_interest';

    /** The logged user has an invitation to review the paper waiting for an answer */
    case PENDING_INVITATION = 'pending_invitation';

    /** The reviewer given is not a reviewer of the paper */
    case TARGET_NOT_ASSIGNED_REVIEWER = 'target_reviewer_not_assigned';

    /** The reviewer given submitted the paper or is one of its co-authors */
    case TARGET_IS_AUTHOR_OR_CO_AUTHOR = 'target_reviewer_is_author_or_co_author';
}
