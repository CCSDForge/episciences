<?php

declare(strict_types=1);

namespace unit\library\Episciences\user;

use Episciences_User_Assignment;
use Episciences_User_AssignmentsManager;
use Episciences_User_Invitation;
use PHPUnit\Framework\TestCase;
use Zend_Db_Adapter_Abstract;
use Zend_Db_Table_Abstract;

/**
 * A reviewer invited again on a paper (or whose review was entered on their behalf) has a newer assignment than the
 * one of their older invitation; the answers to an invitation add rows to the same invitation and do not count.
 * Rows are inserted in a transaction that is rolled back after each test.
 *
 * The expired invitations they replace are no longer displayed.
 *
 * @covers Episciences_User_AssignmentsManager::hasNewerReviewerAssignment
 * @covers Episciences_User_AssignmentsManager::withoutReplacedExpiredInvitations
 */
final class Episciences_User_AssignmentsManager_NewerReviewerAssignmentTest extends TestCase
{
    private const int DOCID = 999501;
    private const int UID = 999502;

    private ?Zend_Db_Adapter_Abstract $db = null;

    protected function setUp(): void
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        if (!$db instanceof Zend_Db_Adapter_Abstract) {
            self::markTestSkipped('No database adapter available.');
        }
        $this->db = $db;
        $this->db->beginTransaction();
    }

    protected function tearDown(): void
    {
        $this->db->rollBack();
    }

    /**
     * A reviewer assignment row of the test paper
     *
     * @return int its id
     */
    private function insertAssignment(string $status, int $uid = self::UID, int $tmpUser = 0, int $docId = self::DOCID): int
    {
        $this->db->insert(T_ASSIGNMENTS, [
            'RVID' => RVID,
            'ITEMID' => $docId,
            'ITEM' => Episciences_User_Assignment::ITEM_PAPER,
            'UID' => $uid,
            'TMP_USER' => $tmpUser,
            'ROLEID' => Episciences_User_Assignment::ROLE_REVIEWER,
            'STATUS' => $status,
            'WHEN' => '2024-01-01 10:00:00',
        ]);

        return (int)$this->db->lastInsertId();
    }

    /**
     * An invitation row of the invitation $aid, linked to the assignment row $assignmentId
     */
    private function linkInvitation(int $assignmentId, int $aid, string $status): void
    {
        $this->db->insert(T_USER_INVITATIONS, [
            'AID' => $aid,
            'STATUS' => $status,
            'SENDING_DATE' => '2024-01-01 10:00:00',
            'EXPIRATION_DATE' => '2024-02-01 10:00:00',
        ]);
        $this->db->update(T_ASSIGNMENTS, ['INVITATION_ID' => (int)$this->db->lastInsertId()], ['ID = ?' => $assignmentId]);
    }

    /**
     * A pending invitation of the reviewer (its pending assignment row and its invitation row)
     *
     * @return int the id of the pending assignment row (the AID of the invitation)
     */
    private function insertPendingInvitation(int $uid = self::UID, int $tmpUser = 0, int $docId = self::DOCID): int
    {
        $aid = $this->insertAssignment(Episciences_User_Assignment::STATUS_PENDING, $uid, $tmpUser, $docId);
        $this->linkInvitation($aid, $aid, Episciences_User_Invitation::STATUS_PENDING);

        return $aid;
    }

    public function testAReviewerWithoutOtherAssignmentHasNoNewerOne(): void
    {
        $aid = $this->insertPendingInvitation();

        self::assertFalse(Episciences_User_AssignmentsManager::hasNewerReviewerAssignment($aid));
    }

    public function testAReviewerInvitedAgainHasANewerAssignment(): void
    {
        $aid = $this->insertPendingInvitation();
        $this->insertPendingInvitation();

        self::assertTrue(Episciences_User_AssignmentsManager::hasNewerReviewerAssignment($aid));
    }

    /**
     * The re-invitation saves its pending assignment row before its invitation: a pending row whose invitation was not
     * saved is shown nowhere, it does not replace the expired invitation (which stays displayed and removable)
     */
    public function testAReInvitationWhoseInvitationWasNotSavedIsNotANewerAssignment(): void
    {
        $aid = $this->insertPendingInvitation();
        $this->insertAssignment(Episciences_User_Assignment::STATUS_PENDING);

        self::assertFalse(Episciences_User_AssignmentsManager::hasNewerReviewerAssignment($aid));
    }

    /**
     * A pending row linked to an invitation id whose invitation row is missing does not replace the expired invitation
     */
    public function testAPendingAssignmentWithAMissingInvitationRowIsNotANewerAssignment(): void
    {
        $aid = $this->insertPendingInvitation();
        $later = $this->insertAssignment(Episciences_User_Assignment::STATUS_PENDING);
        $this->db->update(T_ASSIGNMENTS, ['INVITATION_ID' => 2147483000], ['ID = ?' => $later]);

        self::assertFalse(Episciences_User_AssignmentsManager::hasNewerReviewerAssignment($aid));
    }

    public function testAReviewEnteredOnBehalfOfTheReviewerIsANewerAssignment(): void
    {
        $aid = $this->insertPendingInvitation();
        $this->insertAssignment(Episciences_User_Assignment::STATUS_ACTIVE);

        self::assertTrue(Episciences_User_AssignmentsManager::hasNewerReviewerAssignment($aid));
    }

    /**
     * Accepting an invitation adds an assignment row and an invitation row to the same invitation
     */
    public function testTheAnswerToTheSameInvitationIsNotANewerAssignment(): void
    {
        $aid = $this->insertPendingInvitation();
        $answer = $this->insertAssignment(Episciences_User_Assignment::STATUS_ACTIVE);
        $this->linkInvitation($answer, $aid, Episciences_User_Invitation::STATUS_ACCEPTED);

        self::assertFalse(Episciences_User_AssignmentsManager::hasNewerReviewerAssignment($aid));
    }

    public function testAnEarlierAssignmentOfTheReviewerIsNotANewerOne(): void
    {
        $this->insertPendingInvitation();
        $aid = $this->insertPendingInvitation();

        self::assertFalse(Episciences_User_AssignmentsManager::hasNewerReviewerAssignment($aid));
    }

    public function testAnotherReviewerIsNotANewerAssignment(): void
    {
        $aid = $this->insertPendingInvitation();
        $this->insertPendingInvitation(self::UID + 1);

        self::assertFalse(Episciences_User_AssignmentsManager::hasNewerReviewerAssignment($aid));
    }

    /**
     * A temporary reviewer and a reviewer with an account are different people, even with the same id
     */
    public function testATemporaryReviewerWithTheSameIdIsNotANewerAssignment(): void
    {
        $aid = $this->insertPendingInvitation();
        $this->insertPendingInvitation(self::UID, 1);

        self::assertFalse(Episciences_User_AssignmentsManager::hasNewerReviewerAssignment($aid));
    }

    public function testTheSameReviewerOnAnotherPaperIsNotANewerAssignment(): void
    {
        $aid = $this->insertPendingInvitation();
        $this->insertPendingInvitation(self::UID, 0, self::DOCID + 1);

        self::assertFalse(Episciences_User_AssignmentsManager::hasNewerReviewerAssignment($aid));
    }

    public function testAnUnknownAssignmentHasNoNewerOne(): void
    {
        self::assertFalse(Episciences_User_AssignmentsManager::hasNewerReviewerAssignment(0));
    }

    /**
     * An invitation as listed per status by Episciences_PapersManager::getInvitations()
     *
     * @return array<string, mixed>
     */
    private static function invitation(int $assignmentId): array
    {
        return ['ASSIGNMENT_ID' => $assignmentId, 'ASSIGNMENT_STATUS' => Episciences_User_Assignment::STATUS_PENDING];
    }

    public function testTheExpiredInvitationOfAReviewerInvitedAgainIsReplaced(): void
    {
        $replaced = $this->insertPendingInvitation();
        $newer = $this->insertPendingInvitation();
        $otherReviewer = $this->insertPendingInvitation(self::UID + 1);

        $invitations = Episciences_User_AssignmentsManager::withoutReplacedExpiredInvitations([
            Episciences_User_Assignment::STATUS_PENDING => [self::invitation($newer)],
            Episciences_User_Assignment::STATUS_EXPIRED => [
                self::invitation($replaced),
                self::invitation($otherReviewer),
            ],
        ]);

        self::assertSame([
            Episciences_User_Assignment::STATUS_PENDING => [self::invitation($newer)],
            Episciences_User_Assignment::STATUS_EXPIRED => [self::invitation($otherReviewer)],
        ], $invitations);
    }

    public function testTheExpiredInvitationOfAReviewerNotInvitedAgainIsKept(): void
    {
        $aid = $this->insertPendingInvitation();
        // another reviewer invited after the expiration
        $this->insertPendingInvitation(self::UID + 1);

        $invitations = [Episciences_User_Assignment::STATUS_EXPIRED => [self::invitation($aid)]];

        self::assertSame($invitations, Episciences_User_AssignmentsManager::withoutReplacedExpiredInvitations($invitations));
    }

    public function testInvitationsWithoutExpiredOnesAreUnchanged(): void
    {
        $invitations = [Episciences_User_Assignment::STATUS_ACTIVE => [self::invitation(1)]];

        self::assertSame($invitations, Episciences_User_AssignmentsManager::withoutReplacedExpiredInvitations($invitations));
    }
}
