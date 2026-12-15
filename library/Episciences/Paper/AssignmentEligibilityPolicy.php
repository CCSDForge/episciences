<?php

declare(strict_types=1);

namespace Episciences\Paper;

/**
 * Who may be assigned to a paper: a user holding a role offered for the assignment, who is neither
 * its contributor nor one of its co-authors, has not declared a conflict of interest with it (when
 * the journal handles conflicts of interest) and has not declined to handle it.
 */
final class AssignmentEligibilityPolicy
{
    private function __construct()
    {
    }

    /**
     * The first rule the candidate does not meet, null when the candidate may be assigned
     */
    public static function check(AssignmentCandidate $candidate, bool $conflictsOfInterestEnabled): ?AssignmentIneligibility
    {
        if (!$candidate->hasRequiredRole) {
            return AssignmentIneligibility::ROLE_REQUIRED;
        }

        if ($candidate->isContributor) {
            return AssignmentIneligibility::CONTRIBUTOR;
        }

        if ($candidate->isCoAuthor) {
            return AssignmentIneligibility::CO_AUTHOR;
        }

        if ($conflictsOfInterestEnabled && $candidate->hasDeclaredConflict) {
            return AssignmentIneligibility::CONFLICT_DECLARED;
        }

        if ($candidate->hasDeclinedPaper) {
            return AssignmentIneligibility::PAPER_DECLINED;
        }

        return null;
    }
}
