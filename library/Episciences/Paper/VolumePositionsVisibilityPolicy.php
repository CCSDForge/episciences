<?php

declare(strict_types=1);

namespace Episciences\Paper;

/**
 * Which papers of a volume a user may see in the master-volume position refresh response.
 *
 * Follows the paper list encapsulation order: secretaries always see all journal papers;
 * editors follow editor encapsulation; copy editors follow copy-editor encapsulation;
 * any other role (including guest editors alone) sees assigned papers only.
 * Own submissions and papers with a declared conflict of interest are excluded, except
 * for the paper currently being updated.
 */
final class VolumePositionsVisibilityPolicy
{
    private function __construct()
    {
    }

    public static function seesEveryJournalPaper(VolumePositionsViewer $viewer): bool
    {
        if ($viewer->isSecretary) {
            return true;
        }

        if ($viewer->isEditor) {
            return !$viewer->encapsulateEditors;
        }

        if ($viewer->isCopyEditor) {
            return !$viewer->encapsulateCopyEditors;
        }

        return false;
    }

    /**
     * @param list<int> $candidatePaperIds
     * @param list<int> $assignedPaperIds
     * @param list<int> $ownPaperIds
     * @param list<int> $conflictedPaperIds
     * @return list<int>
     */
    public static function filterVisiblePaperIds(
        VolumePositionsViewer $viewer,
        array $candidatePaperIds,
        array $assignedPaperIds,
        array $ownPaperIds,
        array $conflictedPaperIds,
        int $currentPaperId
    ): array {
        $seesAll = self::seesEveryJournalPaper($viewer);
        $visible = [];

        foreach ($candidatePaperIds as $paperId) {
            if ($paperId === $currentPaperId) {
                $visible[] = $paperId;
                continue;
            }

            if (in_array($paperId, $ownPaperIds, true) || in_array($paperId, $conflictedPaperIds, true)) {
                continue;
            }

            if ($seesAll || in_array($paperId, $assignedPaperIds, true)) {
                $visible[] = $paperId;
            }
        }

        return $visible;
    }
}
