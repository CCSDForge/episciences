<?php

declare(strict_types=1);

namespace Episciences\Reviewer;

use Episciences_Paper;
use Episciences_Reviewer_Reviewing;
use Episciences_User_Assignment;

/**
 * Invitation history of one reviewer, from the rows of StatsQuery: grouped by paper and version, with
 * the status of each attempt. Shown to the journal managers (reviewersstats/detail).
 */
final class InvitationHistory
{
    /**
     * Display-only pseudo status (not one of Episciences_Reviewer_Reviewing's real status
     * codes): a superseded attempt that was never individually resolved (no report, not
     * declined) and whose paper no longer canBeReviewed(). Reusing STATUS_OBSOLETE /
     * STATUS_UNANSWERED there is misleading once a *later* attempt for the same reviewer/
     * paper did produce a completed report — canBeReviewed() is false simply because the
     * paper's review concluded successfully (accepted, revision requested, published, ...),
     * not because the article went stale. Typical case: an unanswered first invitation
     * superseded a few days later by a second one that was accepted and completed; the
     * paper is now STATUS_WAITING_FOR_MAJOR_REVISION, a normal successful outcome, not an
     * obsolete paper.
     */
    public const int STATUS_SUPERSEDED_REPLACED = 100;

    /** REVIEWER_REPORT.STATUS of a submitted report */
    private const int REPORT_COMPLETED = 2;

    /**
     * Same reviewer, same paper, invited more than once (re-invitation, reassignment after
     * a cancellation, ...) creates a brand new USER_ASSIGNMENT row every time rather than
     * updating the existing one, so a reviewer can hold several assignment rows for the
     * exact same paper version. Left as raw rows, that
     * reads as unexplained duplicate titles. This groups by paper (all versions of the same
     * paper together, newest version first), and within one version orders attempts newest
     * first, flagging every attempt except the current one (the attempt of the completed
     * report, else the latest) as superseded so the view can set them apart.
     *
     * @param array<int, array<string, mixed>> $rows
     * @param array<int, Episciences_Paper> $papers
     * @return array<int, array<string, mixed>>
     */
    public static function group(array $rows, array $papers): array
    {
        foreach ($rows as &$row) {
            $paper = $papers[(int)$row['docid']] ?? null;
            $row['version'] = $paper?->getVersion();
            // PAPERID is shared by all the versions of a paper; many repositories have no concept identifier
            $paperId = (int)$paper?->getPaperid();
            $row['concept_identifier'] = $paperId > 0
                ? 'paperid:' . $paperId
                : ($paper?->getConcept_identifier() ?? ('docid:' . $row['docid']));
        }
        unset($row);

        $latestDateByDocId = [];
        $latestDateByConcept = [];
        foreach ($rows as $row) {
            $date = (string)($row['assignment_date'] ?? '');
            $docId = $row['docid'];
            $concept = $row['concept_identifier'];
            if (!isset($latestDateByDocId[$docId]) || $date > $latestDateByDocId[$docId]) {
                $latestDateByDocId[$docId] = $date;
            }
            if (!isset($latestDateByConcept[$concept]) || $date > $latestDateByConcept[$concept]) {
                $latestDateByConcept[$concept] = $date;
            }
        }

        // REVIEWER_REPORT has no foreign key to a specific assignment attempt — only
        // (UID, DOCID) — so joining it fans the *same* single report out across every
        // attempt for that reviewer/paper: a paper re-invited/reassigned several times
        // showed "completed review" on every attempt even though only one report was ever
        // submitted. The most *recent* attempt is not necessarily the right owner either:
        // a report can be completed while the first assignment is active, then a *later*,
        // unrelated event (a new version requested) auto-unassigns the reviewer, creating one more row with no INVITATION_ID at all
        // and the latest WHEN — naively picking "latest" attached the completed report to
        // that unassignment row instead of the one actually active when it was submitted.
        // The correct owner is the attempt with the latest WHEN that is still <= the
        // report's own completion date; falls back to the latest attempt overall when the
        // report isn't completed yet (no date to compare against).
        $reportOwnerDateByDocId = [];
        $completedDocIds = [];
        foreach ($rows as $row) {
            $reportDate = $row['review_update_date'] !== null ? (string)$row['review_update_date'] : null;
            if ($reportDate === null) {
                continue;
            }
            if ((int)$row['review_status'] === self::REPORT_COMPLETED) {
                $completedDocIds[$row['docid']] = true;
            }
            $date = (string)($row['assignment_date'] ?? '');
            $docId = $row['docid'];
            if ($date <= $reportDate && (!isset($reportOwnerDateByDocId[$docId]) || $date > $reportOwnerDateByDocId[$docId])) {
                $reportOwnerDateByDocId[$docId] = $date;
            }
        }

        foreach ($rows as &$row) {
            $docId = $row['docid'];
            $date = (string)($row['assignment_date'] ?? '');
            $reportOwnerDate = $reportOwnerDateByDocId[$docId] ?? $latestDateByDocId[$docId];
            // The attempt that led to a completed report stays the one to show: a later row (typically
            // the reviewer unassigned when a new version is requested) must not hide the review.
            $currentDate = isset($completedDocIds[$docId]) ? $reportOwnerDate : $latestDateByDocId[$docId];
            $row['is_superseded'] = $date !== $currentDate;
            if ($date !== $reportOwnerDate) {
                $row['review_status'] = null;
                $row['review_update_date'] = null;
            }

            $row['status_code'] = self::statusCode($row, $papers[(int)$docId] ?? null);

            // A superseded attempt that was never individually resolved (no report of its
            // own, not declined) reads as misleading once relabelled OBSOLETE/UNANSWERED by
            // statusCode() — that computation reflects the *paper's current* status,
            // which is also false (canBeReviewed() === false) for a paper whose review simply
            // concluded successfully (accepted, revision requested, published, ...). Since
            // it's superseded, its outcome is definitionally superseded by whatever the later
            // attempt(s) show — a real DECLINED or COMPLETE stays as-is (a fact about this
            // specific attempt), everything else becomes a neutral "replaced" marker.
            if (
                $row['is_superseded']
                && in_array(
                    $row['status_code'],
                    [Episciences_Reviewer_Reviewing::STATUS_OBSOLETE, Episciences_Reviewer_Reviewing::STATUS_UNANSWERED],
                    true
                )
            ) {
                $row['status_code'] = self::STATUS_SUPERSEDED_REPLACED;
            }
        }
        unset($row);

        usort($rows, static function (array $a, array $b) use ($latestDateByConcept): int {
            return [$latestDateByConcept[$b['concept_identifier']], $b['concept_identifier'], (float)$b['version'], (string)$b['assignment_date']]
                <=> [$latestDateByConcept[$a['concept_identifier']], $a['concept_identifier'], (float)$a['version'], (string)$a['assignment_date']];
        });

        $previousConcept = null;
        foreach ($rows as &$row) {
            $row['is_new_paper_group'] = $row['concept_identifier'] !== $previousConcept;
            $previousConcept = $row['concept_identifier'];
        }
        unset($row);

        return $rows;
    }

    /**
     * Reproduces Episciences_Reviewer_Reviewing::loadStatus() exactly (same decision tree,
     * same Episciences_User_Assignment::STATUS_DECLINED / Episciences_Paper::canBeReviewed()
     * checks) so the detail page uses the identical vocabulary as the "Mes relectures"
     * dashboard panel, from a single raw SQL row instead of a hydrated Reviewing object.
     *
     * @param array<string, mixed> $row
     */
    public static function statusCode(array $row, ?Episciences_Paper $paper): int
    {
        $canBeReviewed = $paper !== null && $paper->canBeReviewed();
        $reviewStatus = $row['review_status'] !== null ? (int)$row['review_status'] : null;

        if ($reviewStatus !== null) {
            if ($reviewStatus === self::REPORT_COMPLETED) {
                return Episciences_Reviewer_Reviewing::STATUS_COMPLETE;
            }
            if (!$canBeReviewed) {
                return Episciences_Reviewer_Reviewing::STATUS_NOT_NEED_REVIEWING;
            }
            return $reviewStatus === 1 ? Episciences_Reviewer_Reviewing::STATUS_WIP : Episciences_Reviewer_Reviewing::STATUS_PENDING;
        }

        if (!$canBeReviewed) {
            return Episciences_Reviewer_Reviewing::STATUS_OBSOLETE;
        }

        return $row['assignment_status'] === Episciences_User_Assignment::STATUS_DECLINED
            ? Episciences_Reviewer_Reviewing::STATUS_DECLINED
            : Episciences_Reviewer_Reviewing::STATUS_UNANSWERED;
    }
}
