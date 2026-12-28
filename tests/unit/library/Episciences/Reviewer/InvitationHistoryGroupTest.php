<?php

declare(strict_types=1);

namespace unit\library\Episciences\Reviewer;

use Episciences\Reviewer\InvitationHistory;
use Episciences_Reviewer_Reviewing;
use PHPUnit\Framework\TestCase;

/**
 * @covers \Episciences\Reviewer\InvitationHistory
 */
final class InvitationHistoryGroupTest extends TestCase
{
    private int $lastAssignmentId = 0;

    /**
     * @param array<int, array<string, mixed>> $rows
     * @param array<int, FakeVersionedPaper> $papers
     * @return array<int, array<string, mixed>>
     */
    private function enrichAndGroupRows(array $rows, array $papers): array
    {
        return InvitationHistory::group($rows, $papers);
    }

    /**
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private function row(array $overrides): array
    {
        return array_merge([
            'assignment_id' => ++$this->lastAssignmentId,
            'docid' => 1,
            'assignment_status' => 'pending',
            'assignment_date' => '2026-01-01 00:00:00',
            'deadline' => null,
            'invitation_status' => 'pending',
            'sending_date' => null,
            'answer' => null,
            'answer_date' => null,
            'review_status' => null,
            'review_update_date' => null,
        ], $overrides);
    }

    public function testOnlyTheMostRecentAttemptPerPaperIsNotSuperseded(): void
    {
        // Regression guard: the same reviewer, same paper version, invited/reassigned
        // several times over as many weeks — each attempt is its own
        // USER_ASSIGNMENT row. Only the latest should read as "current".
        $rows = [
            $this->row(['docid' => 90103, 'assignment_date' => '2026-05-22 09:35:42']),
            $this->row(['docid' => 90103, 'assignment_date' => '2026-06-05 07:20:44']),
            $this->row(['docid' => 90103, 'assignment_date' => '2026-05-22 09:52:32']),
        ];
        $papers = [90103 => new FakeVersionedPaper(8.0, 'concept-A')];

        $grouped = $this->enrichAndGroupRows($rows, $papers);

        $superseded = array_column($grouped, 'is_superseded', 'assignment_date');
        self::assertFalse($superseded['2026-06-05 07:20:44']);
        self::assertTrue($superseded['2026-05-22 09:35:42']);
        self::assertTrue($superseded['2026-05-22 09:52:32']);
    }

    public function testTheAttemptOfACompletedReportIsTheCurrentOneDespiteALaterUnassignment(): void
    {
        $rows = [
            $this->row(['docid' => 90101, 'assignment_date' => '2026-01-07 10:30:23']),
            $this->row(['docid' => 90101, 'assignment_date' => '2026-04-07 12:30:32', 'review_status' => 2, 'review_update_date' => '2026-05-06 12:05:21']),
            // The reviewer unassigned when a new version was requested: later, and without invitation
            $this->row(['docid' => 90101, 'assignment_date' => '2026-06-18 10:55:02']),
        ];

        $grouped = $this->enrichAndGroupRows($rows, [90101 => new FakeVersionedPaper(2.0, 'concept-dichotomy')]);

        self::assertSame(
            ['2026-06-18 10:55:02' => true, '2026-04-07 12:30:32' => false, '2026-01-07 10:30:23' => true],
            array_column($grouped, 'is_superseded', 'assignment_date')
        );
        $statusByDate = array_column($grouped, 'status_code', 'assignment_date');
        self::assertSame(Episciences_Reviewer_Reviewing::STATUS_COMPLETE, $statusByDate['2026-04-07 12:30:32']);
        self::assertNotSame(Episciences_Reviewer_Reviewing::STATUS_COMPLETE, $statusByDate['2026-06-18 10:55:02']);
    }

    public function testOnlyOneOfTheAttemptsOfTheSameSecondIsCurrent(): void
    {
        $date = '2026-01-07 10:30:23';
        $rows = [
            $this->row(['assignment_id' => 7, 'docid' => 1, 'assignment_date' => $date]),
            $this->row(['assignment_id' => 8, 'docid' => 1, 'assignment_date' => $date]),
            $this->row(['assignment_id' => 9, 'docid' => 2, 'assignment_date' => $date, 'review_status' => 2, 'review_update_date' => $date]),
            $this->row(['assignment_id' => 10, 'docid' => 2, 'assignment_date' => $date]),
        ];
        $papers = [1 => new FakeVersionedPaper(1.0, 'concept-A'), 2 => new FakeVersionedPaper(1.0, 'concept-B')];

        $superseded = array_column($this->enrichAndGroupRows($rows, $papers), 'is_superseded', 'assignment_id');
        ksort($superseded);

        self::assertSame([7 => true, 8 => false, 9 => false, 10 => true], $superseded);
    }

    public function testVersionsWithoutConceptIdentifierAreGroupedByPaper(): void
    {
        $rows = [
            $this->row(['docid' => 11, 'assignment_date' => '2026-01-01 00:00:00']),
            $this->row(['docid' => 20, 'assignment_date' => '2026-02-01 00:00:00']),
            $this->row(['docid' => 12, 'assignment_date' => '2026-03-01 00:00:00']),
        ];
        $papers = [
            11 => new FakeVersionedPaper(1.0, null, paperId: 11),
            12 => new FakeVersionedPaper(2.0, null, paperId: 11),
            20 => new FakeVersionedPaper(1.0, null, paperId: 20),
        ];

        $grouped = $this->enrichAndGroupRows($rows, $papers);

        self::assertSame([12, 11, 20], array_column($grouped, 'docid'));
        self::assertSame([true, false, true], array_column($grouped, 'is_new_paper_group'));
    }

    public function testSupersededAttemptWithNoOwnAnswerShowsAsReplacedNotObsolete(): void
    {
        // Regression guard: a first invitation that was never individually resolved,
        // superseded two days later by a second invitation that was accepted and completed.
        // The paper is now STATUS_WAITING_FOR_MAJOR_REVISION — canBeReviewed()
        // is false because the review process concluded *successfully*, not because the
        // paper went stale. Showing "obsolete review invitation" on the first attempt right
        // next to "completed review" on the second reads as a contradiction; it should read
        // as a neutral "replaced" marker instead.
        $rows = [
            $this->row(['docid' => 90102, 'assignment_date' => '2026-01-08 17:06:27']),
            $this->row(['docid' => 90102, 'assignment_date' => '2026-01-10 14:35:55', 'review_status' => 2, 'review_update_date' => '2026-04-06 12:09:46']),
        ];
        $papers = [90102 => new FakeVersionedPaper(2.0, 'concept-justact')];

        $grouped = $this->enrichAndGroupRows($rows, $papers);

        $statusByDate = array_column($grouped, 'status_code', 'assignment_date');
        self::assertSame(InvitationHistory::STATUS_SUPERSEDED_REPLACED, $statusByDate['2026-01-08 17:06:27']);
        self::assertSame(Episciences_Reviewer_Reviewing::STATUS_COMPLETE, $statusByDate['2026-01-10 14:35:55']);
    }

    public function testSupersededDeclinedAttemptStaysDeclined(): void
    {
        // A real, individually-known fact about a superseded attempt (it was declined) must
        // not be papered over by the neutral "replaced" marker — only an attempt with no
        // terminal answer of its own gets relabelled.
        $rows = [
            $this->row(['docid' => 90102, 'assignment_date' => '2026-01-08 17:06:27', 'assignment_status' => 'declined']),
            $this->row(['docid' => 90102, 'assignment_date' => '2026-01-10 14:35:55', 'review_status' => 2, 'review_update_date' => '2026-04-06 12:09:46']),
        ];
        $papers = [90102 => new FakeVersionedPaper(2.0, 'concept-justact')];

        $grouped = $this->enrichAndGroupRows($rows, $papers);

        $statusByDate = array_column($grouped, 'status_code', 'assignment_date');
        self::assertSame(Episciences_Reviewer_Reviewing::STATUS_DECLINED, $statusByDate['2026-01-08 17:06:27']);
    }

    public function testUnansweredLatestAttemptWithNoLaterSuccessStaysObsolete(): void
    {
        // The *current* (non-superseded) attempt keeps the real "obsolete" status when there
        // genuinely is no later, successful attempt to make that label misleading.
        $rows = [$this->row(['docid' => 90102, 'assignment_date' => '2026-01-08 17:06:27'])];
        $papers = [90102 => new FakeVersionedPaper(2.0, 'concept-justact', reviewable: false)];

        $grouped = $this->enrichAndGroupRows($rows, $papers);

        self::assertSame(Episciences_Reviewer_Reviewing::STATUS_OBSOLETE, $grouped[0]['status_code']);
    }

    public function testRowsAreGroupedByConceptIdentifierNotByDocid(): void
    {
        // Two different DOCIDs (two versions of the same paper) must land in one group;
        // a third, unrelated paper must start its own group.
        $rows = [
            $this->row(['docid' => 100, 'assignment_date' => '2026-04-01 00:00:00']),
            $this->row(['docid' => 101, 'assignment_date' => '2026-05-01 00:00:00']),
            $this->row(['docid' => 200, 'assignment_date' => '2026-03-01 00:00:00']),
        ];
        $papers = [
            100 => new FakeVersionedPaper(1.0, 'concept-A'),
            101 => new FakeVersionedPaper(2.0, 'concept-A'),
            200 => new FakeVersionedPaper(1.0, 'concept-B'),
        ];

        $grouped = $this->enrichAndGroupRows($rows, $papers);

        $newGroupFlags = array_column($grouped, 'is_new_paper_group', 'docid');
        self::assertCount(2, array_filter($newGroupFlags));
        // concept-A is the more recently active group overall, so it sorts first; within it,
        // the newest version (101) sorts before the older one (100).
        self::assertSame([101, 100, 200], array_column($grouped, 'docid'));
    }

    public function testPaperGroupsAreOrderedByMostRecentActivityFirst(): void
    {
        $rows = [
            $this->row(['docid' => 1, 'assignment_date' => '2020-01-01 00:00:00']),
            $this->row(['docid' => 2, 'assignment_date' => '2026-01-01 00:00:00']),
        ];
        $papers = [
            1 => new FakeVersionedPaper(1.0, 'old-paper'),
            2 => new FakeVersionedPaper(1.0, 'recent-paper'),
        ];

        $grouped = $this->enrichAndGroupRows($rows, $papers);

        self::assertSame([2, 1], array_column($grouped, 'docid'));
    }

    public function testMissingPaperFallsBackToPerDocidGrouping(): void
    {
        $rows = [$this->row(['docid' => 42])];

        $grouped = $this->enrichAndGroupRows($rows, []);

        self::assertSame('docid:42', $grouped[0]['concept_identifier']);
        self::assertNull($grouped[0]['version']);
        self::assertTrue($grouped[0]['is_new_paper_group']);
        self::assertFalse($grouped[0]['is_superseded']);
    }
}

/**
 * Minimal stand-in for Episciences_Paper exercising only the accessors
 * InvitationHistory::group() reads.
 */
final class FakeVersionedPaper extends \Episciences_Paper
{
    public function __construct(
        private readonly float $version,
        private readonly ?string $conceptIdentifier,
        private readonly ?bool $reviewable = null,
        private readonly int $paperId = 0
    ) {
    }

    public function getPaperid(): int
    {
        return $this->paperId;
    }

    public function getVersion(): float
    {
        return $this->version;
    }

    public function getConcept_identifier(): ?string
    {
        return $this->conceptIdentifier;
    }

    public function canBeReviewed(): bool
    {
        return $this->reviewable ?? parent::canBeReviewed();
    }
}
