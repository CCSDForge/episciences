<?php

declare(strict_types=1);

namespace Episciences\Paper;

/**
 * Who may update a paper's metadata, choose its main file or change its publication state.
 */
final class PaperEditAccessPolicy
{
    private function __construct()
    {
    }

    public static function checkContributorOrEditorialAccess(PaperEditContext $context): ?PaperEditRefusal
    {
        if ($context->isDeletedOrRemoved) {
            return PaperEditRefusal::DELETED_OR_REMOVED;
        }

        if ($context->isOwner || $context->isCoAuthor) {
            return null;
        }

        if (!$context->isEditorialStaffOfPaper) {
            return PaperEditRefusal::ROLE_OR_ASSIGNMENT_REQUIRED;
        }

        return $context->hasConflict ? PaperEditRefusal::CONFLICT_OF_INTEREST : null;
    }

    public static function checkAuthorMetadataEdit(PaperEditContext $context): ?PaperEditRefusal
    {
        if ($context->isDeletedOrRemoved) {
            return PaperEditRefusal::DELETED_OR_REMOVED;
        }

        if (!$context->isPublished && ($context->isOwner || $context->isCoAuthor)) {
            return null;
        }

        if (!($context->isSecretary || $context->isAssignedEditor)) {
            return PaperEditRefusal::ROLE_OR_ASSIGNMENT_REQUIRED;
        }

        return $context->hasConflict ? PaperEditRefusal::CONFLICT_OF_INTEREST : null;
    }

    public static function checkMasterFileEdit(PaperEditContext $context): ?PaperEditRefusal
    {
        if ($context->isDeletedOrRemoved) {
            return PaperEditRefusal::DELETED_OR_REMOVED;
        }

        if ($context->isOwner) {
            return null;
        }

        if (!($context->isSecretary || $context->isAssignedEditor)) {
            return PaperEditRefusal::ROLE_OR_ASSIGNMENT_REQUIRED;
        }

        return $context->hasConflict ? PaperEditRefusal::CONFLICT_OF_INTEREST : null;
    }

    public static function checkAbandonPublicationProcess(PaperEditContext $context): ?PaperEditRefusal
    {
        if ($context->isDeletedOrRemoved) {
            return PaperEditRefusal::DELETED_OR_REMOVED;
        }

        if (!$context->isAbandonableStatus) {
            return PaperEditRefusal::STATUS_NOT_EDITABLE;
        }

        if ($context->canOwnerAbandon && $context->isOwner) {
            return null;
        }

        if (!($context->isSecretary || ($context->canEditorAbandon && $context->isAssignedEditor))) {
            return PaperEditRefusal::ROLE_OR_ASSIGNMENT_REQUIRED;
        }

        return $context->hasConflict ? PaperEditRefusal::CONFLICT_OF_INTEREST : null;
    }

    public static function checkContinuePublicationProcess(PaperEditContext $context): ?PaperEditRefusal
    {
        if (!$context->isAbandoned) {
            return PaperEditRefusal::NOT_ABANDONED;
        }

        if (!$context->isSecretary) {
            return PaperEditRefusal::ROLE_OR_ASSIGNMENT_REQUIRED;
        }

        if ($context->isOwner || $context->isCoAuthor) {
            return PaperEditRefusal::OWN_SUBMISSION;
        }

        return $context->hasConflict ? PaperEditRefusal::CONFLICT_OF_INTEREST : null;
    }
}
