<?php

declare(strict_types=1);

namespace Episciences\Paper;

/**
 * Facts about the logged user, for an unpublished version on which a conflict of interest applies to them.
 */
final readonly class PaperViewContext
{
    public function __construct(
        /** Owner, co-author or reviewer of the paper */
        public bool $isContributor,
        /** Handles the paper for the journal */
        public bool $isEditorialStaff,
        /** Has not answered the conflict of interest declaration yet */
        public bool $isDeclarationPending
    ) {
    }
}
