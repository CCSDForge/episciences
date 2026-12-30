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
    private const OTHER_RVID = 9999;

    protected function setUp(): void
    {
        self::loadController('journal', 'AdministratepaperController');
        // The links of the mails are built with the default route
        $router = \Zend_Controller_Front::getInstance()->getRouter();
        if (!$router->hasRoute('default')) {
            $router->addDefaultRoutes();
        }
        $this->logInAs([Episciences_Acl::ROLE_GUEST_EDITOR]);
    }

    /**
     * The paper is only found by the queries that are not restricted to another journal than its own
     */
    private function givenPaper(int $ownerUid = self::PAPER_OWNER_UID, int $vid = self::VID, int $rvid = RVID): void
    {
        $this->givenJournal();
        $row = [
            'DOCID' => self::DOCID,
            'PAPERID' => self::DOCID,
            'RVID' => $rvid,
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
            'RECORD' => '<oai_dc:dc xmlns:oai_dc="http://www.openarchives.org/OAI/2.0/oai_dc/"'
                . ' xmlns:dc="http://purl.org/dc/elements/1.1/">'
                . '<dc:title>A paper</dc:title><dc:creator>Doe, Jane</dc:creator></oai_dc:dc>',
        ];
        $this->db->respondTo('/FROM `PAPERS`/', static function (string $sql) use ($row, $rvid): array {
            $scopedRvid = preg_match('/\bRVID = (\d+)/', $sql, $matches) === 1 ? (int)$matches[1] : null;

            return $scopedRvid === null || $scopedRvid === $rvid ? [$row] : [];
        });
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
            [['http_forbidden', 'paper_permissions', self::DOCID]],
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
            [['http_forbidden', 'paper_permissions', self::DOCID]],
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

    public function testSaveReassignmentAnswersNotFoundForUnknownPaper(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);

        $request = $this->postRequest([
            'docid' => (string)self::DOCID,
            'editor' => (string)self::OTHER_EDITOR_UID,
        ], true);

        $result = $this->dispatch(\AdministratepaperController::class, 'savereassignment', $request);

        self::assertSame(404, $result->statusCode());
        $this->assertRefusedWithMessage($result->output);
        $this->assertNothingWritten();
    }

    public function testSaveReassignmentByAssignedEditorHandsThePaperOver(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_GUEST_EDITOR]);
        $this->givenReassignableSpecialIssuePaper([self::UID]);
        // The unassignment mail formats the submission date
        if (!\Zend_Registry::isRegistered('Zend_Locale')) {
            \Zend_Registry::set('Zend_Locale', new \Zend_Locale('en'));
        }

        $result = $this->dispatchValidReassignment();

        self::assertSame(200, $result->statusCode());
        self::assertSame(['status' => 1], json_decode($result->output, true));
        self::assertSame([
            [self::UID, Episciences_User_Assignment::STATUS_INACTIVE],
            [self::OTHER_EDITOR_UID, Episciences_User_Assignment::STATUS_ACTIVE],
        ], $this->paperEditorAssignmentsWritten());
        self::assertSame([], $this->loggedEvents());
    }

    public function testTheEditorWhoReassignsAPaperReceivesAValidLinkToIt(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_GUEST_EDITOR])->setEmail('editor@example.org');
        $this->givenReassignableSpecialIssuePaper([self::UID]);
        // Template customised by the journal: the link is in its subject, which is kept in the mail log
        $key = 'custom_' . \Episciences_Mail_TemplatesManager::TYPE_PAPER_EDITOR_UNASSIGN;
        $this->db->respondTo("/FROM `MAIL_TEMPLATE` WHERE \\(`KEY` = '" . $key . "'/", [
            ['ID' => 2, 'PARENTID' => 1, 'RVID' => RVID, 'RVCODE' => RVCODE, 'KEY' => $key, 'TYPE' => 'paper_editor_assign'],
        ]);
        \Zend_Registry::set('Zend_Locale', new \Zend_Locale('en'));
        \Zend_Registry::set('languages', ['en']);
        \Zend_Registry::set('Zend_Translate', new \Zend_Translate([
            'adapter' => \Zend_Translate::AN_ARRAY,
            'content' => [$key . \Episciences_Mail_TemplatesManager::SUFFIX_TPL_SUBJECT => 'Link: %%PAPER_URL%%'],
            'locale' => 'en',
        ]));

        $this->dispatchValidReassignment();

        $subjects = [];
        foreach ($this->db->inserts() as $insert) {
            if ($insert['table'] === T_MAIL_LOG) {
                $subjects[] = $insert['values']['SUBJECT'] ?? null;
            }
        }
        self::assertSame(['Link: ' . APPLICATION_URL . '/paper/view/id/' . self::DOCID], $subjects);
    }

    public function testSaveReassignmentByUnassignedSecretaryOnlyAddsTheTargetEditor(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $this->givenReassignableSpecialIssuePaper([]);

        $result = $this->dispatchValidReassignment();

        self::assertSame(200, $result->statusCode());
        self::assertSame(['status' => 1], json_decode($result->output, true));
        self::assertSame(
            [[self::OTHER_EDITOR_UID, Episciences_User_Assignment::STATUS_ACTIVE]],
            $this->paperEditorAssignmentsWritten()
        );
    }

    public function testSaveReassignmentRefusesAPaperOfAnotherJournal(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $this->givenReassignableSpecialIssuePaper([], self::OTHER_RVID);

        $result = $this->dispatchValidReassignment();

        self::assertSame(404, $result->statusCode());
        $this->assertRefusedWithMessage($result->output);
        self::assertSame([['not_found_masked', 'paper_not_in_journal', self::DOCID]], $this->loggedEvents('reason', 'docid'));
        $this->assertNothingWritten();
    }

    public function testSaveReassignmentRefusesAPaperWithAConflictOfInterest(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        // No answer to the conflict of interest check yet: the paper may not be managed
        $this->givenReassignableSpecialIssuePaper([], RVID, [Episciences_Review::SETTING_SYSTEM_IS_COI_ENABLED => '1']);

        $result = $this->dispatchValidReassignment();

        self::assertSame(403, $result->statusCode());
        $this->assertRefusedWithMessage($result->output);
        self::assertContains(['http_forbidden', 'conflict_of_interest'], $this->loggedEvents());
        $this->assertNothingWritten();
    }

    public function testReassignmentFormOfAPaperOfAnotherJournal(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $this->givenReassignableSpecialIssuePaper([], self::OTHER_RVID);

        $request = $this->xhrPostRequest([], false, ['docid' => (string)self::DOCID]);
        $result = $this->dispatch(\AdministratepaperController::class, 'reassign', $request);

        self::assertSame(404, $result->statusCode());
        self::assertSame('', $result->body());
        self::assertFalse(isset($result->view->js_editors), 'the editors of the volume are not shown');
        self::assertSame([['not_found_masked', 'paper_not_in_journal', self::DOCID]], $this->loggedEvents('reason', 'docid'));
    }

    public function testReassignmentFormOfAnUnassignedGuestEditor(): void
    {
        $this->givenReassignableSpecialIssuePaper([]);

        $request = $this->xhrPostRequest([], false, ['docid' => (string)self::DOCID]);
        $result = $this->dispatch(\AdministratepaperController::class, 'reassign', $request);

        self::assertSame(403, $result->statusCode());
        self::assertFalse(isset($result->view->js_editors));
        self::assertContains(['http_forbidden', 'paper_permissions'], $this->loggedEvents());
    }

    public function testReassignmentFormForASecretary(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $this->givenReassignableSpecialIssuePaper([]);

        $request = $this->xhrPostRequest([], false, ['docid' => (string)self::DOCID]);
        $result = $this->dispatch(\AdministratepaperController::class, 'reassign', $request);

        self::assertSame(200, $result->statusCode());
        self::assertSame([(string)self::OTHER_EDITOR_UID], array_map('strval', array_keys(json_decode($result->view->js_editors, true))));
        self::assertSame([], $this->loggedEvents());
    }

    /**
     * A paper of a special issue whose journal lets editors reassign papers; OTHER_EDITOR_UID is an editor
     * of the volume.
     *
     * @param list<int> $paperEditorUids editors currently assigned to the paper
     * @param int $rvid journal of the paper and of its volume, only found by the queries not restricted to another journal
     * @param array<string, string> $journalSettings other settings of the current journal
     */
    private function givenReassignableSpecialIssuePaper(array $paperEditorUids, int $rvid = RVID, array $journalSettings = []): void
    {
        $this->givenJournal([
            Episciences_Review::SETTING_EDITORS_CAN_REASSIGN_ARTICLES => '1',
        ] + $journalSettings);
        $this->givenPaper(self::PAPER_OWNER_UID, self::VID, $rvid);
        $volume = ['VID' => self::VID, 'RVID' => $rvid, 'POSITION' => 1];
        $this->db->respondTo('/FROM `VOLUME` WHERE \(VID = ' . self::VID . '\)/', static function (string $sql) use ($volume, $rvid): array {
            $scopedRvid = preg_match('/\bRVID = (\d+)/', $sql, $matches) === 1 ? (int)$matches[1] : null;

            return $scopedRvid === null || $scopedRvid === $rvid ? [$volume] : [];
        });
        $this->db->respondTo('/FROM `VOLUME_SETTING` WHERE \(VID = ' . self::VID . '\)/', [[
            'SETTING' => Episciences_Volume::SETTING_SPECIAL_ISSUE,
            'VALUE' => '1',
        ]]);
        $this->db->respondTo(
            "/WHERE \\(ITEM = 'volume'\\) AND \\(ITEMID = " . self::VID . '\)/',
            [self::editorAssignmentRow(self::OTHER_EDITOR_UID)]
        );
        $this->db->respondTo(
            "/WHERE \\(ITEM = 'paper'\\) AND \\(ITEMID = " . self::DOCID . "\\) AND \\(ROLEID = 'editor'\\)/",
            array_map(self::editorAssignmentRow(...), $paperEditorUids)
        );
    }

    /**
     * @return array<string, mixed>
     */
    private static function editorAssignmentRow(int $uid): array
    {
        return [
            'UID' => $uid,
            'STATUS' => Episciences_User_Assignment::STATUS_ACTIVE,
            'WHEN' => '2026-01-01 00:00:00',
            'LANGUEID' => 'en',
            'SCREEN_NAME' => 'Editor ' . $uid,
            'RVID' => RVID,
            'ROLEID' => Episciences_Acl::ROLE_EDITOR,
        ];
    }

    private function dispatchValidReassignment(): \unit\modules\support\DispatchResult
    {
        $request = $this->postRequest([
            'docid' => (string)self::DOCID,
            'editor' => (string)self::OTHER_EDITOR_UID,
            'subject' => 'New paper',
            'body' => '<p>Please handle this paper</p>',
        ], true);

        return $this->dispatch(\AdministratepaperController::class, 'savereassignment', $request);
    }

    /**
     * Editor assignments written on the paper, in order: [uid, status]
     *
     * @return list<array{0: int, 1: mixed}>
     */
    private function paperEditorAssignmentsWritten(): array
    {
        $written = [];
        foreach ($this->db->inserts() as $insert) {
            $values = $insert['values'];
            if ($insert['table'] === T_ASSIGNMENTS
                && ($values['ITEM'] ?? null) === Episciences_User_Assignment::ITEM_PAPER
                && ($values['ROLEID'] ?? null) === Episciences_User_Assignment::ROLE_EDITOR
            ) {
                $written[] = [(int)$values['UID'], $values['STATUS']];
            }
        }

        return $written;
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
