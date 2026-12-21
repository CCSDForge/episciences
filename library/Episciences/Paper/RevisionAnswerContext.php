<?php

declare(strict_types=1);

namespace Episciences\Paper;

/**
 * Decision inputs for answering a revision request of a paper of the current journal.
 */
final readonly class RevisionAnswerContext
{
    public function __construct(
        public bool $isLogged,
        public bool $isOwner,
        public bool $isSecretary,
        public bool $hasConflict,
    ) {
    }
}
