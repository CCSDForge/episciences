<?php

declare(strict_types=1);

namespace Episciences\Paper;

/**
 * Who may resolve the latest version identifier of a paper from a dashboard lookup.
 */
final class PaperLookupAccessPolicy
{
    private function __construct()
    {
    }

    public static function isAllowed(PaperLookupContext $context): bool
    {
        return match ($context->origin) {
            PaperLookupOrigin::MY_SUBMISSIONS => $context->isOwnerOrCoAuthor,
            PaperLookupOrigin::ASSIGNED_ARTICLES => $context->isAssignedToPaper && !$context->hasDeclaredConflict,
            PaperLookupOrigin::MANAGE => $context->canManageEveryPaper && !$context->hasDeclaredConflict,
        };
    }
}
