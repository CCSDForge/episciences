<?php

declare(strict_types=1);

namespace Episciences\Paper\Review;

/**
 * Accounts of the directory offered to the reviewer invitation of a paper
 */
final readonly class ReviewerCandidateSearchResult
{
    /**
     * @param array<int, array<string, mixed>> $accounts offered accounts, by uid
     */
    public function __construct(
        public ReviewerCandidateSelection $selection,
        public array $accounts,
    ) {
    }
}
