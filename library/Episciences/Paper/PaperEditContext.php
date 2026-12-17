<?php

declare(strict_types=1);

namespace Episciences\Paper;

/**
 * Decision inputs for paper metadata, master-file and publication-process edits.
 */
final readonly class PaperEditContext
{
    public function __construct(
        public bool $isDeletedOrRemoved,
        public bool $isPublished,
        public bool $isAbandoned,
        public bool $isAbandonableStatus,
        public bool $isOwner,
        public bool $isCoAuthor,
        public bool $isSecretary,
        public bool $isEditorialStaffOfPaper,
        public bool $isAssignedEditor,
        public bool $hasConflict,
        public bool $canOwnerAbandon,
        public bool $canEditorAbandon,
    ) {
    }
}
