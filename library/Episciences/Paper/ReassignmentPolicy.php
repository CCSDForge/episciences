<?php

declare(strict_types=1);

namespace Episciences\Paper;

/**
 * Single source of truth for paper editor reassignment eligibility.
 *
 * Shared between the reassignment modal and its save action so both enforce
 * the exact same journal/volume settings, paper access, and target editor rules.
 */
final class ReassignmentPolicy
{
    public static function canOpenReassignment(
        bool $isSpecialIssue,
        bool $editorsCanReassign,
        int $actingUid,
        bool $isSecretary,
        bool $isPaperEditor,
        int $paperOwnerUid
    ): ?ReassignmentRefusal {
        if (!$isSpecialIssue || !$editorsCanReassign) {
            return ReassignmentRefusal::NOT_ALLOWED_BY_SETTINGS;
        }

        if ($actingUid <= 0 || $actingUid === $paperOwnerUid || (!$isSecretary && !$isPaperEditor)) {
            return ReassignmentRefusal::NOT_AUTHORIZED_ON_PAPER;
        }

        return null;
    }

    /**
     * Returns volume editor UIDs eligible to receive the paper, excluding the acting
     * user and editors already assigned to the paper.
     *
     * @param array<int|string> $volumeEditorUids
     * @param array<int|string> $paperEditorUids
     * @return list<int>
     */
    public static function filterEligibleEditorUids(
        array $volumeEditorUids,
        array $paperEditorUids,
        int $actingUid
    ): array {
        $assignedLookup = [];
        foreach ($paperEditorUids as $uid) {
            $intUid = (int)$uid;
            if ($intUid > 0) {
                $assignedLookup[$intUid] = true;
            }
        }

        $eligible = [];
        foreach ($volumeEditorUids as $uid) {
            $intUid = (int)$uid;
            if ($intUid <= 0 || $intUid === $actingUid || isset($assignedLookup[$intUid])) {
                continue;
            }
            $eligible[] = $intUid;
        }

        return array_values(array_unique($eligible));
    }

    /**
     * Validates a reassignment submission end-to-end.
     *
     * @param array<int|string> $volumeEditorUids
     * @param array<int|string> $paperEditorUids
     */
    public static function checkReassignment(
        bool $isSpecialIssue,
        bool $editorsCanReassign,
        int $actingUid,
        bool $isSecretary,
        bool $isPaperEditor,
        int $paperOwnerUid,
        int $targetEditorUid,
        array $volumeEditorUids,
        array $paperEditorUids
    ): ?ReassignmentRefusal {
        $accessRefusal = self::canOpenReassignment(
            $isSpecialIssue,
            $editorsCanReassign,
            $actingUid,
            $isSecretary,
            $isPaperEditor,
            $paperOwnerUid
        );

        if ($accessRefusal !== null) {
            return $accessRefusal;
        }

        $eligibleUids = self::filterEligibleEditorUids($volumeEditorUids, $paperEditorUids, $actingUid);

        if ($targetEditorUid <= 0 || !in_array($targetEditorUid, $eligibleUids, true)) {
            return ReassignmentRefusal::INVALID_TARGET_EDITOR;
        }

        return null;
    }
}
