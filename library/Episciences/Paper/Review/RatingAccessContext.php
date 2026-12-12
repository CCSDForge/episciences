<?php

declare(strict_types=1);

namespace Episciences\Paper\Review;

/**
 * What decides who may rate a paper, and on behalf of whom: the logged user, the reviewer
 * given in the request (null when none is given) and their relations with the paper.
 */
final readonly class RatingAccessContext
{
    /**
     * @param int $loggedUid the logged user
     * @param int|null $requestedReviewerUid the reviewer the rating is written for, null when none is given
     * @param bool $isAssignedReviewer the logged user is a reviewer of the paper (active or inactive)
     * @param bool $isAuthorOrCoAuthor the logged user submitted the paper or is one of its co-authors
     * @param bool $isEditorialMember the logged user is a secretary, an editor, or an editor of the paper
     * @param bool $hasEditorialPermission the journal rules (editors encapsulation, guest editors) give the logged user access to the paper
     * @param bool $hasConflictOfInterest the logged user declared a conflict of interest with the paper
     * @param bool $hasPendingInvitation the logged user has an invitation to review the paper waiting for an answer
     * @param bool $isTargetAssignedReviewer the reviewer given is a reviewer of the paper (active or inactive)
     * @param bool $isTargetAuthorOrCoAuthor the reviewer given submitted the paper or is one of its co-authors
     */
    public function __construct(
        public int $loggedUid,
        public ?int $requestedReviewerUid,
        public bool $isAssignedReviewer,
        public bool $isAuthorOrCoAuthor,
        public bool $isEditorialMember,
        public bool $hasEditorialPermission,
        public bool $hasConflictOfInterest,
        public bool $hasPendingInvitation,
        public bool $isTargetAssignedReviewer,
        public bool $isTargetAuthorOrCoAuthor,
    ) {
    }

    public function isForOwnRating(): bool
    {
        return $this->requestedReviewerUid === $this->loggedUid;
    }
}
