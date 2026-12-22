<?php

declare(strict_types=1);

namespace Episciences\Paper;

/**
 * The editorial staff in conflict of interest with an unpublished version sees no more than the page on which
 * they declare it. Contributors keep the page of their role.
 */
final class PaperViewPolicy
{
    private function __construct()
    {
    }

    public static function decide(PaperViewContext $context): PaperViewMode
    {
        if ($context->isContributor || !$context->isEditorialStaff) {
            return PaperViewMode::FULL;
        }

        return $context->isDeclarationPending ? PaperViewMode::CONFLICT_DECLARATION : PaperViewMode::CONFLICT_SUMMARY;
    }
}
