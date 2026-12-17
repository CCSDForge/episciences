<?php

declare(strict_types=1);

namespace Episciences\Paper;

/**
 * Decision inputs for resolving the latest version of a paper from a dashboard lookup.
 */
final readonly class PaperLookupContext
{
    public function __construct(
        public PaperLookupOrigin $origin,
        public bool $isOwnerOrCoAuthor,
        public bool $canManageEveryPaper,
        public bool $isAssignedToPaper,
        public bool $hasDeclaredConflict,
    ) {
    }
}
