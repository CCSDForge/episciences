<?php

declare(strict_types=1);

namespace Episciences\Paper;

/**
 * Paper and caller facts evaluated when deleting a conflict of interest declaration.
 */
final readonly class CoiManagementContext
{
    public function __construct(
        public bool $isSecretary,
        public bool $isDeletedOrRemoved,
        public bool $isOwnerOrCoAuthor,
        public bool $hasConflict
    ) {
    }
}
