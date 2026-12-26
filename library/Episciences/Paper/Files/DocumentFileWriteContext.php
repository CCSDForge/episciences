<?php

declare(strict_types=1);

namespace Episciences\Paper\Files;

/**
 * Roles of the user on a paper, for the upload and the removal of the files attached to a message about it
 * (see DocumentFilePolicy::isDocumentAttachmentWritable()).
 */
final readonly class DocumentFileWriteContext
{
    /**
     * @param bool $isOwnerOrCoAuthor the user is the owner or a co-author of the paper
     * @param bool $isEditorialStaff the user handles the paper for the journal (see DocumentFilePolicy)
     * @param bool $hasConflict the user is in conflict of interest with the paper (declared or not answered yet)
     */
    public function __construct(
        public bool $isOwnerOrCoAuthor,
        public bool $isEditorialStaff,
        public bool $hasConflict,
    ) {
    }
}
