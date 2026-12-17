<?php

declare(strict_types=1);

namespace Episciences\Paper;

/**
 * Reason a conflict of interest operation is refused by CoiManagementPolicy.
 */
enum CoiManagementRefusal: string
{
    case NOT_SECRETARY = 'coi_delete_not_allowed';
    case DELETED_OR_REMOVED = 'deleted_or_removed';
    case OWN_SUBMISSION = 'own_submission';
    case CONFLICT_OF_INTEREST = 'conflict_of_interest';
}
