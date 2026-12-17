<?php

declare(strict_types=1);

namespace Episciences\Paper;

/**
 * What is known of a user about to be assigned to a paper (editor, copy editor...).
 */
final readonly class AssignmentCandidate
{
    public function __construct(
        /** Holds, in the journal or in the volume of the paper, a role offered for this assignment */
        public bool $hasRequiredRole,
        /** Submitted the paper */
        public bool $isContributor,
        /** Is a co-author of the paper */
        public bool $isCoAuthor,
        /** Has declared a conflict of interest with the paper */
        public bool $hasDeclaredConflict,
        /** Has declined to handle the paper */
        public bool $hasDeclinedPaper,
    ) {
    }
}
