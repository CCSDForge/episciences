<?php

declare(strict_types=1);

namespace Episciences\Paper;

/**
 * Who records a new version of a paper of the current journal.
 */
final class NewVersionPolicy
{
    private function __construct()
    {
    }

    /**
     * The paper's owner and the secretaries (with the administrators and chief editors) without conflict of
     * interest on the paper answer its revision requests.
     */
    public static function mayAnswerRevisionRequest(RevisionAnswerContext $context): bool
    {
        if (!$context->isLogged) {
            return false;
        }

        return $context->isOwner || ($context->isSecretary && !$context->hasConflict);
    }

    /**
     * The paper's contributors (owner and co-authors) and its editorial staff without conflict of interest record
     * its final version, as on the other contributor pages (see PaperEditAccessPolicy::checkContributorOrEditorialAccess()).
     */
    public static function mayRecordFinalVersion(NewVersionContext $context): bool
    {
        if ($context->isDeletedOrRemoved) {
            return false;
        }

        if ($context->answer->isOwner || $context->isCoAuthor) {
            return true;
        }

        return $context->isEditorialStaffOfPaper && !$context->answer->hasConflict;
    }

    /**
     * A document is submitted as a new version of the paper by whoever answers its revision requests or records
     * its final version.
     */
    public static function mayLinkNewVersion(NewVersionContext $context): bool
    {
        return self::mayAnswerRevisionRequest($context->answer) || self::mayRecordFinalVersion($context);
    }
}
