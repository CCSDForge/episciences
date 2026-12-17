<?php

declare(strict_types=1);

namespace Episciences\Paper\Review;

/**
 * Who may rate a paper, and on behalf of whom.
 *
 * - no reviewer given: the logged user rates as a reviewer of the paper;
 * - the logged user given as reviewer: an editorial member rates the paper themselves;
 * - another reviewer given: an editorial member writes the rating of a reviewer of the paper.
 *
 * Authors and co-authors never rate their paper, nor have it rated on their behalf.
 */
final class RatingAccessPolicy
{
    private function __construct()
    {
    }

    /**
     * Why the rating page is refused, null when it is open
     */
    public static function check(RatingAccessContext $context): ?RatingAccessRefusal
    {
        if ($context->isAuthorOrCoAuthor) {
            return RatingAccessRefusal::AUTHOR_OR_CO_AUTHOR;
        }

        if ($context->requestedReviewerUid === null) {
            return $context->isAssignedReviewer ? null : RatingAccessRefusal::ASSIGNED_REVIEWER_REQUIRED;
        }

        $editorialRefusal = self::checkEditorialMember($context);

        if ($editorialRefusal !== null) {
            return $editorialRefusal;
        }

        if ($context->isForOwnRating()) {
            return $context->hasPendingInvitation ? RatingAccessRefusal::PENDING_INVITATION : null;
        }

        return self::checkTargetReviewer($context);
    }

    private static function checkEditorialMember(RatingAccessContext $context): ?RatingAccessRefusal
    {
        return match (true) {
            !$context->isEditorialMember => RatingAccessRefusal::EDITORIAL_ROLE_REQUIRED,
            !$context->hasEditorialPermission => RatingAccessRefusal::PAPER_PERMISSIONS,
            $context->hasConflictOfInterest => RatingAccessRefusal::CONFLICT_OF_INTEREST,
            default => null,
        };
    }

    private static function checkTargetReviewer(RatingAccessContext $context): ?RatingAccessRefusal
    {
        return match (true) {
            !$context->isTargetAssignedReviewer => RatingAccessRefusal::TARGET_NOT_ASSIGNED_REVIEWER,
            $context->isTargetAuthorOrCoAuthor => RatingAccessRefusal::TARGET_IS_AUTHOR_OR_CO_AUTHOR,
            default => null,
        };
    }
}
