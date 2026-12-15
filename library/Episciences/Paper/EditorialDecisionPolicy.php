<?php

declare(strict_types=1);

namespace Episciences\Paper;

/**
 * Who may take the editorial decisions that are not covered by the paper management permissions.
 */
final class EditorialDecisionPolicy
{
    /**
     * The final version of an accepted paper is requested by the secretaries and the copy editors,
     * when the journal allows revisions after acceptance.
     */
    public static function mayRequestFinalVersion(bool $revisionsAfterAcceptance, bool $isSecretary, bool $isCopyEditor): bool
    {
        return $revisionsAfterAcceptance && ($isSecretary || $isCopyEditor);
    }

    /**
     * Without an editorial role, a copy editor publishes the papers they copy-edit, once approved by their author.
     *
     * @param bool $hasEditorialRole secretary, editor or guest editor of the journal
     */
    public static function mayPublish(bool $hasEditorialRole, bool $isApprovedByAuthor, bool $isAssignedCopyEditor): bool
    {
        return $hasEditorialRole || ($isApprovedByAuthor && $isAssignedCopyEditor);
    }
}
