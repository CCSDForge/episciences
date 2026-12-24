<?php

declare(strict_types=1);

namespace Episciences\Paper\Review;

/**
 * Accounts offered by an account search of the reviewer invitation
 */
final readonly class ReviewerCandidateSelection
{
    /**
     * @param bool $found at least one account matches the search, offered or not
     * @param list<int> $offeredUids
     */
    public function __construct(
        public bool $found,
        public array $offeredUids,
        public EmptyCandidateListReason $emptyReason,
    ) {
    }
}
