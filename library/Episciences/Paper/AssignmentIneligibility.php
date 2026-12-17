<?php

declare(strict_types=1);

namespace Episciences\Paper;

/**
 * Why a user may not be assigned to a paper.
 */
enum AssignmentIneligibility
{
    /** The user holds none of the roles offered for this assignment */
    case ROLE_REQUIRED;

    /** The user submitted the paper */
    case CONTRIBUTOR;

    /** The user is a co-author of the paper */
    case CO_AUTHOR;

    /** The user has declared a conflict of interest with the paper */
    case CONFLICT_DECLARED;

    /** The user has declined to handle the paper */
    case PAPER_DECLINED;
}
