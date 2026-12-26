<?php

declare(strict_types=1);

namespace Episciences\Paper;

/**
 * Decision inputs for recording a new version of a paper of the current journal.
 */
final readonly class NewVersionContext
{
    public function __construct(
        public RevisionAnswerContext $answer,
        public bool $isDeletedOrRemoved,
        public bool $isCoAuthor,
        public bool $isEditorialStaffOfPaper,
    ) {
    }
}
