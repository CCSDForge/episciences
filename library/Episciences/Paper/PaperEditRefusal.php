<?php

declare(strict_types=1);

namespace Episciences\Paper;

/**
 * Outcome of checking whether a user may edit a paper or change its publication process.
 */
enum PaperEditRefusal: string
{
    case DELETED_OR_REMOVED = 'paper_deleted_or_removed';
    case STATUS_NOT_EDITABLE = 'paper_status_not_editable';
    case CONFLICT_OF_INTEREST = 'conflict_of_interest';
    case OWN_SUBMISSION = 'own_submission';
    case ROLE_OR_ASSIGNMENT_REQUIRED = 'paper_edit_role_required';
    case NOT_ABANDONED = 'paper_not_abandoned';
}
