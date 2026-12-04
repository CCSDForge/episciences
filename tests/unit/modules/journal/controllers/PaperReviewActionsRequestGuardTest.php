<?php

declare(strict_types=1);

namespace unit\modules\journal\controllers;

use Episciences_Acl;
use Episciences_Review;
use Episciences_Reviewer;
use Episciences_User_Assignment;
use Episciences_Volume;
use unit\library\Episciences\Security\SecurityLogCaptureTrait;
use unit\modules\ControllerTestCase;

/**
 * Behavioral tests for POST + CSRF and per-paper authorization checks on:
 * - AdministratepaperController::savereviewerremovalAction
 * - AdministratepaperController::savereassignmentAction
 * - AdministratepaperController::refreshratingAction
 */
final class PaperReviewActionsRequestGuardTest extends ControllerTestCase
{
    use SecurityLogCaptureTrait;

    private const DOCID = 55;
    private const VID = 7;
    private const PAPER_OWNER_UID = 999;
    private const REVIEWER_UID = 888;
    private const OTHER_EDITOR_UID = 500;
    private const ASSIGNMENT_ID = 123;

    protected function setUp(): void
    {
        self::loadController('journal', 'AdministratepaperController');
        $this->logInAs([Episciences_Acl::ROLE_GUEST_EDITOR]);
    }

    private function givenPaper(int $ownerUid = self::PAPER_OWNER_UID, int $vid = self::VID): void
    {
        $this->db->respondTo('/FROM `PAPERS`/', [[
            'DOCID' => self::DOCID,
            'PAPERID' => self::DOCID,
            'RVID' => RVID,
            'VID' => $vid,
            'SID' => 0,
            'UID' => $ownerUid,
            'STATUS' => 0,
            'VERSION' => 1,
            'IDENTIFIER' => '1234',
            'REPOID' => 1,
            'FLAG' => 'submitted',
            'WHEN' => '2026-01-01 00:00:00',
            'SUBMISSION_DATE' => '2026-01-01 00:00:00',
            'MODIFICATION_DATE' => '2026-01-01 00:00:00',
            'PUBLICATION_DATE' => null,
        ]]);
    }

    private function givenReviewerAssignment(): void
    {
        $this->db->respondTo('/FROM `USER_ASSIGNMENT` WHERE \(ID = [\'"]?' . self::ASSIGNMENT_ID . '[\'"]?\)/', [[
            'ID' => self::ASSIGNMENT_ID,
            'INVITATION_ID' => null,
            'RVID' => RVID,
            'ITEMID' => self::DOCID,
            'ITEM' => Episciences_User_Assignment::ITEM_PAPER,
            'UID' => self::REVIEWER_UID,
            'ROLEID' => Episciences_User_Assignment::ROLE_REVIEWER,
            'STATUS' => Episciences_User_Assignment::STATUS_ACTIVE,
            'WHEN' => '2026-01-01 00:00:00',
            'DEADLINE' => null,
            'TMP_USER' => 0,
        ]]);
    }

    private function assertNothingWritten(): void
    {
        self::assertSame([], $this->db->inserts());
        self::assertSame([], $this->db->updates());
        self::assertSame([], $this->db->deletes());
    }

    /**
     * The JSON answer of a refused Ajax action: status 0 and a message for the user
     */
    private function assertRefusedWithMessage(string $output): void
    {
        $decoded = json_decode($output, true);
        self::assertIsArray($decoded);
        self::assertSame(0, $decoded['status']);
        self::assertIsString($decoded['message']);
        self::assertNotSame('', $decoded['message']);
    }

    // ------------------------------------------------------------------
    // savereviewerremovalAction
    // ------------------------------------------------------------------

    public function testSaveReviewerRemovalRejectsGetRequest(): void
    {
        $request = $this->getRequest([
            'aid' => (string)self::ASSIGNMENT_ID,
            'status' => Episciences_Reviewer::STATUS_UNINVITED,
        ]);

        $result = $this->dispatch(\AdministratepaperController::class, 'savereviewerremoval', $request);

        self::assertSame(405, $result->statusCode());
        $this->assertNothingWritten();
    }

    public function testSaveReviewerRemovalRejectsPostWithoutToken(): void
    {
        $this->requestToken();

        $request = $this->postRequest([
            'aid' => (string)self::ASSIGNMENT_ID,
            'status' => Episciences_Reviewer::STATUS_UNINVITED,
        ], false);

        $result = $this->dispatch(\AdministratepaperController::class, 'savereviewerremoval', $request);

        self::assertSame(403, $result->statusCode());
        $this->assertRefusedWithMessage($result->output);
        self::assertSame([['csrf_failed', 'missing']], $this->loggedEvents());
        $this->assertNothingWritten();
    }

    public function testSaveReviewerRemovalRejectsUnassignedGuestEditor(): void
    {
        $this->givenReviewerAssignment();
        $this->givenPaper();

        $request = $this->postRequest([
            'aid' => (string)self::ASSIGNMENT_ID,
            'status' => Episciences_Reviewer::STATUS_UNINVITED,
        ], true);

        $result = $this->dispatch(\AdministratepaperController::class, 'savereviewerremoval', $request);

        self::assertSame(403, $result->statusCode());
        $this->assertRefusedWithMessage($result->output);
        self::assertSame(
            [['http_forbidden', 'reviewer_removal_scope', self::DOCID]],
            $this->loggedEvents('reason', 'docid')
        );
        $this->assertNothingWritten();
    }

    public function testSaveReviewerRemovalRejectsPaperContributorEvenWithSecretaryRole(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY], self::PAPER_OWNER_UID);
        $this->givenReviewerAssignment();
        $this->givenPaper(self::PAPER_OWNER_UID);

        $request = $this->postRequest([
            'aid' => (string)self::ASSIGNMENT_ID,
            'status' => Episciences_Reviewer::STATUS_UNINVITED,
        ], true);

        $result = $this->dispatch(\AdministratepaperController::class, 'savereviewerremoval', $request);

        self::assertSame(403, $result->statusCode());
        $this->assertNothingWritten();
    }

    // ------------------------------------------------------------------
    // savereassignmentAction
    // ------------------------------------------------------------------

    public function testSaveReassignmentRejectsGetRequest(): void
    {
        $request = $this->getRequest(['docid' => (string)self::DOCID]);

        $result = $this->dispatch(\AdministratepaperController::class, 'savereassignment', $request);

        self::assertSame(405, $result->statusCode());
        $this->assertNothingWritten();
    }

    public function testSaveReassignmentRejectsPostWithoutToken(): void
    {
        $this->requestToken();

        $request = $this->postRequest([
            'docid' => (string)self::DOCID,
            'editor' => (string)self::OTHER_EDITOR_UID,
        ], false);

        $result = $this->dispatch(\AdministratepaperController::class, 'savereassignment', $request);

        self::assertSame(403, $result->statusCode());
        $this->assertRefusedWithMessage($result->output);
        self::assertSame([['csrf_failed', 'missing']], $this->loggedEvents());
        $this->assertNothingWritten();
    }

    public function testSaveReassignmentRejectsUnassignedGuestEditor(): void
    {
        $this->givenJournal([
            Episciences_Review::SETTING_EDITORS_CAN_REASSIGN_ARTICLES => '1',
        ]);
        $this->givenPaper();
        $this->db->respondTo('/FROM `VOLUME` WHERE \(VID = ' . self::VID . '\)/', [[
            'VID' => self::VID,
            'RVID' => RVID,
            'POSITION' => 1,
        ]]);
        $this->db->respondTo('/FROM `VOLUME_SETTING` WHERE \(VID = ' . self::VID . '\)/', [[
            'SETTING' => Episciences_Volume::SETTING_SPECIAL_ISSUE,
            'VALUE' => '1',
        ]]);

        $request = $this->postRequest([
            'docid' => (string)self::DOCID,
            'editor' => (string)self::OTHER_EDITOR_UID,
        ], true);

        $result = $this->dispatch(\AdministratepaperController::class, 'savereassignment', $request);

        self::assertSame(403, $result->statusCode());
        $this->assertRefusedWithMessage($result->output);
        self::assertSame(
            [['http_forbidden', 'reassignment_not_authorized_on_paper', self::DOCID]],
            $this->loggedEvents('reason', 'docid')
        );
        $this->assertNothingWritten();
    }

    public function testSaveReassignmentRejectsWhenJournalSettingIsDisabled(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $this->givenJournal([
            Episciences_Review::SETTING_EDITORS_CAN_REASSIGN_ARTICLES => '0',
        ]);
        $this->givenPaper();
        $this->db->respondTo('/FROM `VOLUME` WHERE \(VID = ' . self::VID . '\)/', [[
            'VID' => self::VID,
            'RVID' => RVID,
            'POSITION' => 1,
        ]]);
        $this->db->respondTo('/FROM `VOLUME_SETTING` WHERE \(VID = ' . self::VID . '\)/', [[
            'SETTING' => Episciences_Volume::SETTING_SPECIAL_ISSUE,
            'VALUE' => '1',
        ]]);

        $request = $this->postRequest([
            'docid' => (string)self::DOCID,
            'editor' => (string)self::OTHER_EDITOR_UID,
        ], true);

        $result = $this->dispatch(\AdministratepaperController::class, 'savereassignment', $request);

        self::assertSame(403, $result->statusCode());
        $this->assertRefusedWithMessage($result->output);
        self::assertSame(
            [['http_forbidden', 'reassignment_not_allowed_by_settings', self::DOCID]],
            $this->loggedEvents('reason', 'docid')
        );
        $this->assertNothingWritten();
    }

    public function testSaveReassignmentRejectsTargetEditorNotInVolume(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $this->givenJournal([
            Episciences_Review::SETTING_EDITORS_CAN_REASSIGN_ARTICLES => '1',
        ]);
        $this->givenPaper();
        $this->db->respondTo('/FROM `VOLUME` WHERE \(VID = ' . self::VID . '\)/', [[
            'VID' => self::VID,
            'RVID' => RVID,
            'POSITION' => 1,
        ]]);
        $this->db->respondTo('/FROM `VOLUME_SETTING` WHERE \(VID = ' . self::VID . '\)/', [[
            'SETTING' => Episciences_Volume::SETTING_SPECIAL_ISSUE,
            'VALUE' => '1',
        ]]);

        $request = $this->postRequest([
            'docid' => (string)self::DOCID,
            'editor' => (string)self::OTHER_EDITOR_UID,
        ], true);

        $result = $this->dispatch(\AdministratepaperController::class, 'savereassignment', $request);

        self::assertSame(403, $result->statusCode());
        $this->assertRefusedWithMessage($result->output);
        self::assertSame(
            [['http_forbidden', 'reassignment_invalid_target_editor', self::DOCID]],
            $this->loggedEvents('reason', 'docid')
        );
        $this->assertNothingWritten();
    }

    // ------------------------------------------------------------------
    // refreshratingAction
    // ------------------------------------------------------------------

    public function testRefreshRatingRejectsGetRequest(): void
    {
        $request = $this->getRequest([], [
            'id' => (string)self::DOCID,
            'reviewer_uid' => (string)self::REVIEWER_UID,
        ]);

        $result = $this->dispatch(\AdministratepaperController::class, 'refreshrating', $request);

        self::assertSame(405, $result->statusCode());
        $this->assertNothingWritten();
    }

    public function testRefreshRatingRejectsPostWithoutToken(): void
    {
        $this->requestToken();

        $request = $this->postRequest([], false, [
            'id' => (string)self::DOCID,
            'reviewer_uid' => (string)self::REVIEWER_UID,
        ]);

        $result = $this->dispatch(\AdministratepaperController::class, 'refreshrating', $request);

        self::assertSame(403, $result->statusCode());
        $this->assertNothingWritten();
    }

    public function testRefreshRatingPostWithValidTokenAndMissingIdsRedirectsHome(): void
    {
        $request = $this->postRequest([], true, [
            'id' => '0',
            'reviewer_uid' => '0',
        ]);

        $result = $this->dispatch(\AdministratepaperController::class, 'refreshrating', $request);

        self::assertSame(302, $result->statusCode());
        $this->assertNothingWritten();
    }
}
