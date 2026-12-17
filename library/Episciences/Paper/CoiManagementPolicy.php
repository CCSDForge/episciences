<?php

declare(strict_types=1);

namespace Episciences\Paper;

/**
 * Who may delete or declare a conflict of interest on a paper.
 */
final class CoiManagementPolicy
{
    private function __construct()
    {
    }

    public static function checkDeletion(CoiManagementContext $context): ?CoiManagementRefusal
    {
        if (!$context->isSecretary) {
            return CoiManagementRefusal::NOT_SECRETARY;
        }

        if ($context->isDeletedOrRemoved) {
            return CoiManagementRefusal::DELETED_OR_REMOVED;
        }

        if ($context->isOwnerOrCoAuthor) {
            return CoiManagementRefusal::OWN_SUBMISSION;
        }

        if ($context->hasConflict) {
            return CoiManagementRefusal::CONFLICT_OF_INTEREST;
        }

        return null;
    }

    public static function checkDeclaration(bool $isDeletedOrRemoved, bool $isOwnerOrCoAuthor): ?CoiManagementRefusal
    {
        if ($isDeletedOrRemoved) {
            return CoiManagementRefusal::DELETED_OR_REMOVED;
        }

        if ($isOwnerOrCoAuthor) {
            return CoiManagementRefusal::OWN_SUBMISSION;
        }

        return null;
    }
}
