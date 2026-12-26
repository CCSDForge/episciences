<?php

declare(strict_types=1);

namespace unit\library\Episciences\Reviewer;

use DateTimeImmutable;
use Episciences\Reviewer\StatsCoiFilter;
use Episciences\Reviewer\StatsQuery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Zend_Db_Adapter_Abstract;
use Zend_Db_Table_Abstract;

/**
 * Which assignment a report belongs to, on real rows. Inserted in a transaction rolled back after each test.
 *
 * @covers \Episciences\Reviewer\StatsQuery
 */
final class StatsQueryReportOwnershipTest extends TestCase
{
    private const int DOCID = 999301;
    private const int REVIEWER_UID = 999302;
    private const int EDITOR_UID = 999303;
    private const string EMAIL = 'ada.lovelace@example.org';

    private Zend_Db_Adapter_Abstract $db;

    protected function setUp(): void
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        if (!$db instanceof Zend_Db_Adapter_Abstract) {
            self::markTestSkipped('No database adapter available.');
        }
        $this->db = $db;
        $this->db->beginTransaction();
        $this->db->insert(T_USERS, [
            'UID' => self::REVIEWER_UID,
            'uuid' => '00000000-0000-4000-8000-000000999302',
            'LANGUEID' => 'en',
            'SCREEN_NAME' => 'Ada Lovelace',
            'USERNAME' => 'ada.lovelace.999302',
            'API_PASSWORD' => '',
            'EMAIL' => self::EMAIL,
            'LASTNAME' => 'Lovelace',
            'FIRSTNAME' => 'Ada',
            'REGISTRATION_DATE' => self::monthsAgo(40),
            'IS_VALID' => 1,
        ]);
    }

    protected function tearDown(): void
    {
        if (isset($this->db)) {
            $this->db->rollBack();
        }
    }

    private static function monthsAgo(int $months, int $days = 0): string
    {
        return (new DateTimeImmutable("-$months months -$days days"))->format('Y-m-d H:i:s');
    }

    private function assign(string $status, string $when, ?int $invitationId = null): int
    {
        $this->db->insert(T_ASSIGNMENTS, [
            'RVID' => RVID,
            'ITEMID' => self::DOCID,
            'ITEM' => 'paper',
            'UID' => self::REVIEWER_UID,
            'TMP_USER' => 0,
            'ROLEID' => 'reviewer',
            'STATUS' => $status,
            'WHEN' => $when,
            'INVITATION_ID' => $invitationId,
        ]);

        return (int)$this->db->lastInsertId();
    }

    private function invite(int $assignmentId, string $status, string $date): int
    {
        $this->db->insert(T_USER_INVITATIONS, [
            'AID' => $assignmentId,
            'STATUS' => $status,
            'SENDER_UID' => self::EDITOR_UID,
            'SENDING_DATE' => $date,
            'EXPIRATION_DATE' => $date,
        ]);

        return (int)$this->db->lastInsertId();
    }

    /**
     * An invitation and its answer, stored as the application does: the answer is linked to the pending
     * invitation, and adds an invitation for the same assignment and an assignment linked to the latter
     */
    private function inviteAndAnswer(string $answer, string $sentAt, string $answeredAt): int
    {
        $pendingId = $this->assign('pending', $sentAt);
        $invitationId = $this->invite($pendingId, 'pending', $sentAt);
        $this->db->update(T_ASSIGNMENTS, ['INVITATION_ID' => $invitationId], ['ID = ?' => $pendingId]);
        $this->db->insert(T_USER_INVITATION_ANSWER, ['ID' => $invitationId, 'ANSWER' => $answer, 'ANSWER_DATE' => $answeredAt]);
        $answeredInvitationId = $this->invite($pendingId, $answer === 'yes' ? 'accepted' : 'declined', $answeredAt);

        return $this->assign($answer === 'yes' ? 'active' : 'declined', $answeredAt, $answeredInvitationId);
    }

    private function completeReport(string $completedAt): void
    {
        $this->db->insert(T_REVIEWER_REPORTS, [
            'UID' => self::REVIEWER_UID,
            'DOCID' => self::DOCID,
            'STATUS' => 2,
            'CREATION_DATE' => $completedAt,
            'UPDATE_DATE' => $completedAt,
        ]);
    }

    /** @return array<string, mixed>|null */
    private function stats(?int $periodMonths = 24, bool $isRestricted = false): ?array
    {
        $query = new StatsQuery($this->db);

        return $periodMonths === null
            ? $query->getReviewersGlobalStats(RVID, false, self::REVIEWER_UID, null, isPersonal: true)['data'][0] ?? null
            : $query->getReviewersGlobalStats(RVID, $isRestricted, self::EDITOR_UID, $periodMonths, self::EMAIL)['data'][0] ?? null;
    }

    /** @return array<int, array<string, mixed>> */
    private function details(bool $isRestricted = false): array
    {
        return (new StatsQuery($this->db))->getReviewerInvitationDetails(RVID, self::EMAIL, 0, 0, $isRestricted, self::EDITOR_UID);
    }

    /** @return list<int> */
    private function assignmentsWithReport(): array
    {
        $rows = array_filter($this->details(), static fn(array $row): bool => $row['review_status'] !== null);

        return array_values(array_map(static fn(array $row): int => (int)$row['assignment_id'], $rows));
    }

    public function testTheReportBelongsToTheAttemptActiveWhenItWasCompleted(): void
    {
        $this->inviteAndAnswer('no', self::monthsAgo(9), self::monthsAgo(8));
        $accepted = $this->inviteAndAnswer('yes', self::monthsAgo(7), self::monthsAgo(6));
        $this->completeReport(self::monthsAgo(5));
        $this->assign('inactive', self::monthsAgo(4));

        self::assertSame([$accepted], $this->assignmentsWithReport());
    }

    public function testAttemptsOfTheSameSecondDoNotShareTheReport(): void
    {
        $date = self::monthsAgo(6);
        $this->assign('active', $date);
        $latest = $this->assign('active', $date);
        $this->completeReport(self::monthsAgo(5));

        self::assertSame([$latest], $this->assignmentsWithReport());
    }

    public function testAReportNotCompletedBelongsToTheLatestAttempt(): void
    {
        $this->assign('active', self::monthsAgo(6));
        $latest = $this->assign('active', self::monthsAgo(4));
        $this->db->insert(T_REVIEWER_REPORTS, [
            'UID' => self::REVIEWER_UID,
            'DOCID' => self::DOCID,
            'STATUS' => 1,
            'CREATION_DATE' => self::monthsAgo(6),
            'UPDATE_DATE' => self::monthsAgo(5),
        ]);

        self::assertSame([$latest], $this->assignmentsWithReport());
    }

    public function testTheReviewDelayStartsAtTheAcceptanceThatLedToTheReport(): void
    {
        $this->inviteAndAnswer('no', self::monthsAgo(10), self::monthsAgo(9));
        $this->inviteAndAnswer('yes', self::monthsAgo(8), self::monthsAgo(7));
        $this->inviteAndAnswer('yes', self::monthsAgo(6), self::monthsAgo(3, 10));
        $this->completeReport(self::monthsAgo(3));

        $stats = $this->stats();

        self::assertNotNull($stats);
        self::assertSame(1, (int)$stats['reviews_completed']);
        self::assertEqualsWithDelta(10 * 86400, (float)$stats['avg_review_delay_seconds'], 7200);
    }

    public function testAnUnassignmentDoesNotBringAnOldReviewBackIntoThePeriod(): void
    {
        $this->inviteAndAnswer('yes', self::monthsAgo(30), self::monthsAgo(29));
        $this->completeReport(self::monthsAgo(28));
        $this->assign('inactive', self::monthsAgo(2));

        self::assertNull($this->stats());
        self::assertSame([], $this->details());
        // The reviewer still sees their whole history
        self::assertSame(1, (int)($this->stats(null)['reviews_completed'] ?? 0));
    }

    public function testANewInvitationAfterAnOldReviewIsShownWithoutTheOldReport(): void
    {
        $this->inviteAndAnswer('yes', self::monthsAgo(30), self::monthsAgo(29));
        $this->completeReport(self::monthsAgo(28));
        $this->inviteAndAnswer('yes', self::monthsAgo(3), self::monthsAgo(2));

        self::assertCount(2, $this->details());
        self::assertSame([], $this->assignmentsWithReport());
        self::assertSame(0, (int)($this->stats()['reviews_completed'] ?? -1));
    }

    private function assignEditor(string $status, string $when, string $role): void
    {
        $this->db->insert(T_ASSIGNMENTS, [
            'RVID' => RVID,
            'ITEMID' => self::DOCID,
            'ITEM' => 'paper',
            'UID' => self::EDITOR_UID,
            'TMP_USER' => 0,
            'ROLEID' => $role,
            'STATUS' => $status,
            'WHEN' => $when,
        ]);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function editorRoles(): iterable
    {
        yield 'editor' => ['editor'];
        yield 'guest editor' => ['guest_editor'];
    }

    #[DataProvider('editorRoles')]
    public function testARestrictedEditorOnlySeesThePapersTheyAreAssignedTo(string $role): void
    {
        // The invitations are sent by this editor: it gives no access by itself
        $this->inviteAndAnswer('yes', self::monthsAgo(6), self::monthsAgo(5));
        $this->completeReport(self::monthsAgo(4));
        self::assertNull($this->stats(24, true), 'never assigned');
        self::assertSame([], $this->details(true));

        $this->assignEditor('active', self::monthsAgo(3), $role);
        self::assertSame(1, (int)($this->stats(24, true)['reviews_completed'] ?? 0));
        self::assertCount(2, $this->details(true));

        $this->assignEditor('inactive', self::monthsAgo(2), $role);
        self::assertNull($this->stats(24, true), 'no longer assigned');
        self::assertSame([], $this->details(true));
    }

    /** The paper itself, under review: the figures about what is left to do depend on its status */
    private function addPaperUnderReview(int $docId = self::DOCID, int $authorUid = 1): void
    {
        $row = ['DOCID' => $docId, 'PAPERID' => $docId, 'RVID' => RVID, 'STATUS' => 1, 'UID' => $authorUid];
        foreach ($this->db->describeTable(T_PAPERS) as $name => $column) {
            if (isset($row[$name]) || $column['NULLABLE'] || $column['DEFAULT'] !== null || $column['IDENTITY']) {
                continue;
            }
            $type = (string)$column['DATA_TYPE'];
            $row[$name] = match (true) {
                preg_match("/^enum\\('([^']+)/", $type, $matches) === 1 => $matches[1],
                preg_match('/date|time/', $type) === 1 => self::monthsAgo(6),
                preg_match('/int|float|double|decimal/', $type) === 1 => 0,
                $type === 'json' => '{}',
                default => '',
            };
        }
        $this->db->insert(T_PAPERS, $row);
    }

    private function invitePending(string $sentAt): int
    {
        $id = $this->assign('pending', $sentAt);
        $this->db->update(T_ASSIGNMENTS, ['INVITATION_ID' => $this->invite($id, 'pending', $sentAt)], ['ID = ?' => $id]);

        return $id;
    }

    private function startReport(string $date): void
    {
        $this->db->insert(T_REVIEWER_REPORTS, [
            'UID' => self::REVIEWER_UID, 'DOCID' => self::DOCID, 'STATUS' => 1, 'CREATION_DATE' => $date, 'UPDATE_DATE' => $date,
        ]);
    }

    public function testAnExpiredInvitationIsNoLongerPendingOnceTheReviewerIsInvitedAgain(): void
    {
        $this->addPaperUnderReview();
        $this->invitePending(self::monthsAgo(3));
        self::assertSame(1, (int)($this->stats()['invitations_pending'] ?? -1));

        $this->invitePending(self::monthsAgo(2));
        self::assertSame(1, (int)($this->stats()['invitations_pending'] ?? -1), 'only the latest invitation is pending');

        $this->inviteAndAnswer('yes', self::monthsAgo(1), self::monthsAgo(0, 15));
        $this->startReport(self::monthsAgo(0, 10));
        $stats = $this->stats();
        self::assertSame(0, (int)($stats['invitations_pending'] ?? -1));
        self::assertSame(1, (int)($stats['reviews_pending'] ?? -1));
    }

    public function testAnInvitationSentWithoutAccountIsReplacedByTheOneSentToTheAccount(): void
    {
        $this->addPaperUnderReview();
        $this->db->insert(T_TMP_USER, ['EMAIL' => strtoupper(self::EMAIL), 'FIRSTNAME' => 'Ada', 'LASTNAME' => 'Lovelace', 'LANG' => 'en']);
        $tmpId = (int)$this->db->lastInsertId();
        $first = $this->invitePending(self::monthsAgo(3));
        $this->db->update(T_ASSIGNMENTS, ['UID' => $tmpId, 'TMP_USER' => 1], ['ID = ?' => $first]);
        $this->invitePending(self::monthsAgo(1));

        self::assertSame(1, (int)($this->stats()['invitations_pending'] ?? -1));
    }

    public function testEveryAssignmentOfAPersonLeadsToTheSameReviewer(): void
    {
        $this->db->insert(T_TMP_USER, ['EMAIL' => self::EMAIL, 'FIRSTNAME' => 'Ada', 'LASTNAME' => 'Lovelace', 'LANG' => 'en']);
        $tmpId = (int)$this->db->lastInsertId();
        $withoutAccount = $this->invitePending(self::monthsAgo(3));
        $this->db->update(T_ASSIGNMENTS, ['UID' => $tmpId, 'TMP_USER' => 1], ['ID = ?' => $withoutAccount]);
        $withAccount = $this->invitePending(self::monthsAgo(1));
        $query = new StatsQuery($this->db);

        self::assertSame($withAccount, (int)($this->stats()['assignment_id'] ?? 0));
        foreach ([$withoutAccount, $withAccount] as $assignmentId) {
            $reviewer = $query->findReviewerOfAssignment(RVID, $assignmentId, false, self::EDITOR_UID);
            self::assertNotNull($reviewer);
            self::assertCount(2, $query->getReviewerInvitationDetails(
                RVID, $reviewer['email'], $reviewer['uid'], $reviewer['tmp_user'], false, self::EDITOR_UID
            ));
        }
    }

    public function testOnlyTheReviewerAssignmentsOfTheJournalIdentifyAReviewer(): void
    {
        $query = new StatsQuery($this->db);
        $id = $this->assign('active', self::monthsAgo(1));
        self::assertNotNull($query->findReviewerOfAssignment(RVID, $id, false, self::EDITOR_UID));
        self::assertNull($query->findReviewerOfAssignment(RVID + 1, $id, false, self::EDITOR_UID), 'another journal');
        self::assertNull($query->findReviewerOfAssignment(RVID, PHP_INT_MAX, false, self::EDITOR_UID), 'unknown');

        $this->assignEditor('active', self::monthsAgo(1), 'editor');
        self::assertNull($query->findReviewerOfAssignment(RVID, (int)$this->db->lastInsertId(), false, self::EDITOR_UID), 'an editor');
    }

    /**
     * The same reviewer on a visible paper and on a hidden one: the assignment to the hidden paper must not
     * open the page of the reviewer, which would tell who reviews it.
     */
    public function testAHiddenAssignmentDoesNotTellWhoReviewsThePaper(): void
    {
        $hiddenDocId = self::DOCID + 50;
        $this->addPaperUnderReview();
        $this->addPaperUnderReview($hiddenDocId, self::EDITOR_UID);
        $visible = $this->assign('active', self::monthsAgo(1));
        $hidden = $this->assign('active', self::monthsAgo(1));
        $this->db->update(T_ASSIGNMENTS, ['ITEMID' => $hiddenDocId], ['ID = ?' => $hidden]);
        $query = new StatsQuery($this->db);

        self::assertNotNull($query->findReviewerOfAssignment(RVID, $visible, false, self::EDITOR_UID));
        self::assertNull($query->findReviewerOfAssignment(RVID, $hidden, false, self::EDITOR_UID), 'the viewer is the author');
        self::assertSame($visible, (int)($this->stats()['assignment_id'] ?? 0), 'the list only links visible assignments');

        // Restricted view: only the assigned papers
        self::assertNull($query->findReviewerOfAssignment(RVID, $visible, true, self::EDITOR_UID), 'not assigned');
        $this->assignEditor('active', self::monthsAgo(1), 'editor');
        self::assertNotNull($query->findReviewerOfAssignment(RVID, $visible, true, self::EDITOR_UID));

        // Conflicts of interest: no answer yet
        self::assertNull($query->findReviewerOfAssignment(RVID, $visible, false, self::EDITOR_UID, StatsCoiFilter::ConfirmedNoConflictOnly));
    }

    public function testAReviewIsLateFromTheDayAfterItsDeadline(): void
    {
        $this->addPaperUnderReview();
        $id = $this->assign('active', self::monthsAgo(1));
        $this->startReport(self::monthsAgo(0, 10));
        $today = (string)$this->db->fetchOne('SELECT CURDATE()');

        $this->db->update(T_ASSIGNMENTS, ['DEADLINE' => $today . ' 00:00:00'], ['ID = ?' => $id]);
        self::assertSame(0, (int)($this->stats()['reviews_overdue'] ?? -1));

        $this->db->update(T_ASSIGNMENTS, ['DEADLINE' => (new DateTimeImmutable($today . ' -1 day'))->format('Y-m-d')], ['ID = ?' => $id]);
        self::assertSame(1, (int)($this->stats()['reviews_overdue'] ?? -1));
        self::assertSame(1, (int)($this->stats()['max_overdue_days'] ?? -1));
    }

    public function testTheAccountAnAssignmentWasLinkedFromGivesNoAccess(): void
    {
        // FROM_UID may be the id of a temporary user, equal to the UID of an unrelated guest editor
        $id = $this->assign('active', self::monthsAgo(1));
        $this->db->update(T_ASSIGNMENTS, ['FROM_UID' => self::EDITOR_UID], ['ID = ?' => $id]);

        self::assertNull($this->stats(24, true));
        self::assertSame([], $this->details(true));
        self::assertSame([], (new StatsQuery($this->db))->getReviewerSuggestions(RVID, true, self::EDITOR_UID, 24, self::EMAIL));
    }
}
