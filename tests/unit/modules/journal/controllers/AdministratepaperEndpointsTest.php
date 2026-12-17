<?php

declare(strict_types=1);

namespace unit\modules\journal\controllers;

use AdministratepaperController;
use Ccsd_View_Helper_Message;
use Episciences\Security\AccessLog;
use Episciences_Acl;
use Episciences_CommentsManager;
use Episciences_Paper;
use Episciences_PapersManager;
use Episciences_User_AssignmentsManager;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Zend_Controller_Action_HelperBroker;
use Zend_Controller_Front;
use Zend_Form_Element_Hash;
use Zend_Registry;
use unit\library\Episciences\Security\SecurityLogCaptureTrait;
use unit\modules\ControllerTestCase;
use unit\modules\support\DispatchResult;

require_once dirname(__DIR__, 3) . '/library/Episciences/Security/SecurityLogCaptureTrait.php';

/**
 * Paper management endpoints called with papers, assignments and logs in various situations.
 */
final class AdministratepaperEndpointsTest extends ControllerTestCase
{
    use SecurityLogCaptureTrait;

    private const int DOCID = 12;
    private const int AUTHOR_UID = 99;
    private const int OTHER_RVID = 9999;

    /** @var array<string, mixed>|null journal settings registered before the test, null when there were none */
    private ?array $previousReviewSettings = null;

    #[\Override]
    public static function setUpBeforeClass(): void
    {
        self::loadController('journal', 'AdministratepaperController');
    }

    #[\Override]
    protected function setUp(): void
    {
        Episciences_User_AssignmentsManager::setCachePool(new ArrayAdapter(0, false));
        // The view is shared by the dispatched actions: no variable of a previous test is read
        Zend_Controller_Action_HelperBroker::getStaticHelper('viewRenderer')->view?->clearVars();
        // The forms read the journal settings registered at bootstrap: do not depend on earlier tests
        $this->previousReviewSettings = Zend_Registry::isRegistered('reviewSettings') ? Zend_Registry::get('reviewSettings') : null;
        Zend_Registry::set('reviewSettings', []);
    }

    #[\Override]
    protected function tearDown(): void
    {
        Episciences_User_AssignmentsManager::setCachePool(new ArrayAdapter(0, false));
        if ($this->previousReviewSettings === null) {
            Zend_Registry::getInstance()->offsetUnset('reviewSettings');
        } else {
            Zend_Registry::set('reviewSettings', $this->previousReviewSettings);
        }
    }

    // ------------------------------------------------------------------
    // Fixtures
    // ------------------------------------------------------------------

    /**
     * The paper is only found by the queries that are not restricted to another journal than its own
     *
     * @param array<string, mixed> $columns
     * @param array<string, mixed> $journalSettings
     */
    private function givenPaper(int $rvid = RVID, array $columns = [], array $journalSettings = []): void
    {
        $this->givenJournal($journalSettings);
        $row = array_merge([
            'DOCID' => self::DOCID,
            'PAPERID' => self::DOCID,
            'RVID' => $rvid,
            'VID' => 0,
            'SID' => 0,
            'UID' => self::AUTHOR_UID,
            'STATUS' => Episciences_Paper::STATUS_SUBMITTED,
            'VERSION' => 1,
            'IDENTIFIER' => '1234',
            'REPOID' => 1,
            'FLAG' => 'submitted',
            'WHEN' => '2026-01-01 00:00:00',
            'SUBMISSION_DATE' => '2026-01-01 00:00:00',
            'MODIFICATION_DATE' => '2026-01-01 00:00:00',
        ], $columns);

        $this->db->respondTo('/FROM `PAPERS`/', static function (string $sql) use ($row, $rvid): array {
            $scopedRvid = preg_match('/\bRVID = (\d+)/', $sql, $matches) === 1 ? (int)$matches[1] : null;

            return $scopedRvid === null || $scopedRvid === $rvid ? [$row] : [];
        });
    }

    private function givenAssignment(int $rvid): void
    {
        $this->db->respondTo('/FROM `USER_ASSIGNMENT`/', [[
            'ID' => 5,
            'ITEMID' => self::DOCID,
            'ITEM' => 'paper',
            'UID' => 77,
            'TMP_USER' => 0,
            'ROLEID' => Episciences_Acl::ROLE_REVIEWER,
            'STATUS' => 'active',
            'RVID' => $rvid,
            'WHEN' => '2026-01-01 00:00:00',
            'DEADLINE' => '2026-02-01 00:00:00',
            'INVITATION_ID' => 3,
        ]]);
    }

    /**
     * The user is an editor assigned to the paper
     */
    private function givenEditorOfThePaper(int $uid): void
    {
        // Latest assignment of each editor of the paper, keyed by UID (see Episciences_PapersManager::getEditors())
        $this->db->respondTo('/FROM `USER_ASSIGNMENT`/', static fn(string $sql): array => str_contains($sql, "ROLEID = 'editor'")
            ? [['UID' => $uid, 'STATUS' => 'active', 'WHEN' => '2026-01-01 00:00:00', 'LANGUEID' => 'fr', 'SCREEN_NAME' => 'Editor']]
            : []);
    }

    /**
     * Script and style URLs of the pages, defined by public/const.php outside of the tests
     */
    private function givenPageAssets(): void
    {
        foreach (['VENDOR_JQUERY_UI_THEME_CSS', 'VENDOR_TINYMCE_JQUERY', 'VENDOR_TINYMCE', 'TINYMCE_DIR'] as $constant) {
            if (!defined($constant)) {
                define($constant, '');
            }
        }
    }

    private function givenLog(int $rvid): void
    {
        $this->db->respondTo('/FROM `PAPER_LOG`/', [[
            'LOGID' => 8,
            'PAPERID' => self::DOCID,
            'DOCID' => self::DOCID,
            'UID' => 77,
            'RVID' => $rvid,
            'ACTION' => 'status',
            'DETAIL' => '{}',
            'DATE' => '2026-01-01 00:00:00',
        ]]);
    }

    private function logInAsSecretary(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
    }

    private function assertNothingWritten(): void
    {
        self::assertSame([], $this->db->inserts());
        self::assertSame([], $this->db->updates());
        self::assertSame([], $this->db->deletes());
    }

    private function assertRefused(DispatchResult $result, int $status, string $body = ''): void
    {
        self::assertSame($status, $result->statusCode());
        self::assertSame($body, $result->body());
        self::assertNull($result->redirectUrl());
        $this->assertNothingWritten();
    }

    /**
     * A refused page request sends the user back to their papers with a message, nothing is written
     */
    private function assertSentBackToThePapers(DispatchResult $result, string $message): void
    {
        self::assertSame('/administratepaper/list', $result->redirectUrl());
        $flash = Zend_Controller_Action_HelperBroker::getStaticHelper('FlashMessenger');
        self::assertContains($message, $flash->setNamespace(Ccsd_View_Helper_Message::MSG_ERROR)->getCurrentMessages());
        $flash->clearCurrentMessages();
        $this->assertNothingWritten();
    }

    // ------------------------------------------------------------------
    // Endpoints reading a docid
    // ------------------------------------------------------------------

    /**
     * Endpoints identifying the paper with a docid: action, source of the docid (post or route parameter),
     * name of the docid, expected body
     *
     * @return iterable<string, array{string, string, string, string}>
     */
    public static function docIdEndpoints(): iterable
    {
        yield 'refreshothervolumes' => ['refreshothervolumes', 'post', 'docid', ''];
        yield 'refreshmastervolume' => ['refreshmastervolume', 'post', 'docId', ''];
        yield 'displayinvitations' => ['displayinvitations', 'param', 'docid', ''];
        yield 'invitereviewer' => ['invitereviewer', 'post', 'docid', ''];
        yield 'displayccsdusers' => ['displayccsdusers', 'post', 'paper_id', ''];
        yield 'displayeditors' => ['displayeditors', 'post', 'docid', ''];
        yield 'displaycopyeditors' => ['displaycopyeditors', 'post', 'docid', ''];
        yield 'displaylogs' => ['displaylogs', 'param', 'docid', ''];
        yield 'displaysection' => ['displaysection', 'post', 'docid', ''];
        yield 'refreshallmastervolumes' => ['refreshallmastervolumes', 'post', 'docid', ''];
        yield 'latestversioneditingform' => ['latestversioneditingform', 'post', 'docid', ''];
        yield 'doiform' => ['doiform', 'post', 'docid', ''];
        yield 'publicationdateform' => ['publicationdateform', 'post', 'docid', ''];
        yield 'revisiondeadlineform' => ['revisiondeadlineform', 'post', 'docid', ''];
        yield 'refusedmonitoringform' => ['refusedmonitoringform', 'post', 'docId', ''];
        yield 'editorsform' => ['editorsform', 'post', 'docid', ''];
        yield 'copyeditorsform' => ['copyeditorsform', 'post', 'docid', ''];
        yield 'volumeform' => ['volumeform', 'post', 'docid', ''];
        yield 'othervolumesform' => ['othervolumesform', 'post', 'docid', ''];
        yield 'sectionform' => ['sectionform', 'post', 'docid', ''];
    }

    /**
     * @param string|list<string> $docId an identifier, or an array for a malformed request
     */
    private function dispatchDocIdEndpoint(string $action, string $source, string $key, string|array $docId): DispatchResult
    {
        $request = $source === 'post'
            ? $this->xhrPostRequest([$key => $docId])
            : $this->xhrPostRequest([], false, [$key => $docId]);

        return $this->dispatch(AdministratepaperController::class, $action, $request);
    }

    #[DataProvider('docIdEndpoints')]
    public function testPaperOfAnotherJournal(string $action, string $source, string $key, string $body): void
    {
        $this->logInAsSecretary();
        $this->givenPaper(self::OTHER_RVID);

        $result = $this->dispatchDocIdEndpoint($action, $source, $key, (string)self::DOCID);

        $this->assertRefused($result, 404, $body);
        self::assertSame([[AccessLog::NOT_FOUND_MASKED, 'paper_not_in_journal', self::DOCID]], $this->loggedEvents('reason', 'docid'));
    }

    #[DataProvider('docIdEndpoints')]
    public function testUnknownPaper(string $action, string $source, string $key, string $body): void
    {
        $this->logInAsSecretary();

        $result = $this->dispatchDocIdEndpoint($action, $source, $key, '404404');

        $this->assertRefused($result, 404, $body);
    }

    #[DataProvider('docIdEndpoints')]
    public function testMalformedDocId(string $action, string $source, string $key, string $body): void
    {
        $this->logInAsSecretary();
        $this->givenPaper();

        $result = $this->dispatchDocIdEndpoint($action, $source, $key, [(string)self::DOCID]);

        $this->assertRefused($result, 404, $body);
        foreach ($this->db->selects() as $sql) {
            self::assertStringNotContainsString('`PAPERS`', $sql);
        }
    }

    #[DataProvider('docIdEndpoints')]
    public function testUnassignedGuestEditor(string $action, string $source, string $key, string $body): void
    {
        $this->logInAs([Episciences_Acl::ROLE_GUEST_EDITOR]);
        $this->givenPaper();

        $result = $this->dispatchDocIdEndpoint($action, $source, $key, (string)self::DOCID);

        $this->assertRefused($result, 403, $body);
        self::assertContains([AccessLog::HTTP_FORBIDDEN, 'paper_permissions'], $this->loggedEvents());
    }

    #[DataProvider('docIdEndpoints')]
    public function testOwnSubmission(string $action, string $source, string $key, string $body): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY, Episciences_Acl::ROLE_AUTHOR], self::AUTHOR_UID);
        $this->givenPaper();

        $result = $this->dispatchDocIdEndpoint($action, $source, $key, (string)self::DOCID);

        $this->assertRefused($result, 403, $body);
        self::assertContains([AccessLog::HTTP_FORBIDDEN, 'own_submission'], $this->loggedEvents());
    }

    public function testEditorOfAnotherPaperWithEncapsulatedEditors(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_EDITOR]);
        $this->givenPaper(RVID, [], ['encapsulateEditors' => 1]);

        $result = $this->dispatch(AdministratepaperController::class, 'displaylogs', $this->xhrPostRequest([], false, ['docid' => (string)self::DOCID]));

        $this->assertRefused($result, 403);
    }

    public function testDeletedPaper(): void
    {
        $this->logInAsSecretary();
        $this->givenPaper(RVID, ['STATUS' => Episciences_Paper::STATUS_DELETED]);

        $form = $this->dispatch(AdministratepaperController::class, 'doiform', $this->xhrPostRequest(['docid' => (string)self::DOCID]));
        $this->assertRefused($form, 403);
        self::assertContains([AccessLog::HTTP_FORBIDDEN, 'deleted_or_removed'], $this->loggedEvents());

        $editors = $this->dispatch(AdministratepaperController::class, 'displayeditors', $this->xhrPostRequest(['docid' => (string)self::DOCID, 'partial' => '1']));
        self::assertSame(200, $editors->statusCode());
        self::assertCount(1, $this->loggedEvents(), 'reading a deleted paper is not refused');
    }

    public function testDeletedPaperReadByAnUnassignedGuestEditor(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_GUEST_EDITOR]);
        $this->givenPaper(RVID, ['STATUS' => Episciences_Paper::STATUS_DELETED]);

        $result = $this->dispatch(AdministratepaperController::class, 'displayinvitations', $this->xhrPostRequest(['docid' => (string)self::DOCID, 'partial' => 'false']));

        $this->assertRefused($result, 403);
        self::assertContains([AccessLog::HTTP_FORBIDDEN, 'paper_permissions'], $this->loggedEvents());
    }

    public function testDeletedPaperReadByItsAuthor(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY, Episciences_Acl::ROLE_AUTHOR], self::AUTHOR_UID);
        $this->givenPaper(RVID, ['STATUS' => Episciences_Paper::STATUS_DELETED]);

        $result = $this->dispatch(AdministratepaperController::class, 'displaylogs', $this->xhrPostRequest(['docid' => (string)self::DOCID]));

        $this->assertRefused($result, 403);
        self::assertContains([AccessLog::HTTP_FORBIDDEN, 'own_submission'], $this->loggedEvents());
    }

    public function testLogOfADeletedPaperReadByAnUnassignedGuestEditor(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_GUEST_EDITOR]);
        $this->givenLog(RVID);
        $this->givenPaper(RVID, ['STATUS' => Episciences_Paper::STATUS_DELETED]);

        $result = $this->dispatch(AdministratepaperController::class, 'log', $this->xhrPostRequest([], false, ['id' => '8']));

        $this->assertRefused($result, 403);
        self::assertFalse(isset($result->view->log));
    }

    // ------------------------------------------------------------------
    // Editorial team
    // ------------------------------------------------------------------

    /**
     * Endpoints answering the editorial team with a block or a form, with a text of that block
     *
     * @return iterable<string, array{string, string, string, string}>
     */
    public static function editorialBlocks(): iterable
    {
        yield 'displayeditors' => ['displayeditors', 'post', 'docid', 'Assigner des rédacteurs'];
        yield 'displaycopyeditors' => ['displaycopyeditors', 'post', 'docid', 'Assigner des préparateurs de copie'];
        yield 'displaysection' => ['displaysection', 'post', 'docid', 'Hors rubrique'];
        yield 'latestversioneditingform' => ['latestversioneditingform', 'post', 'docid', 'La version actuelle est la version la plus récente'];
        yield 'doiform' => ['doiform', 'post', 'docid', 'DOI'];
        yield 'publicationdateform' => ['publicationdateform', 'post', 'docid', 'Date de publication'];
        yield 'refreshothervolumes' => ['refreshothervolumes', 'post', 'docid', 'aucun'];
        yield 'refreshmastervolume' => ['refreshmastervolume', 'post', 'docId', 'aucun'];
        yield 'volumeform' => ['volumeform', 'post', 'docid', 'id="volume-form-' . self::DOCID . '"'];
        yield 'othervolumesform' => ['othervolumesform', 'post', 'docid', 'id="volumes-form-' . self::DOCID . '"'];
        yield 'sectionform' => ['sectionform', 'post', 'docid', 'id="section-assignment-form-' . self::DOCID . '"'];
    }

    #[DataProvider('editorialBlocks')]
    public function testSecretaryGetsTheBlock(string $action, string $source, string $key, string $text): void
    {
        $this->logInAsSecretary();
        $this->givenPaper();

        $result = $this->dispatchDocIdEndpoint($action, $source, $key, (string)self::DOCID);

        self::assertSame(200, $result->statusCode());
        self::assertStringContainsString($text, $result->body());
        self::assertSame([], $this->loggedEvents());
        $this->assertNothingWritten();
    }

    /**
     * Same blocks for an editor assigned to the paper: the editors block lists them, with their decline button
     *
     * @return iterable<string, array{string, string, string, string}>
     */
    public static function assignedEditorBlocks(): iterable
    {
        foreach (self::editorialBlocks() as $name => $endpoint) {
            yield $name => $name === 'displayeditors'
                ? ['displayeditors', 'post', 'docid', 'getRefusedMonitoringForm(' . self::DOCID . ')']
                : $endpoint;
        }
    }

    #[DataProvider('assignedEditorBlocks')]
    public function testAssignedGuestEditorGetsTheBlock(string $action, string $source, string $key, string $text): void
    {
        $this->logInAs([Episciences_Acl::ROLE_GUEST_EDITOR]);
        $this->givenPaper();
        $this->givenEditorOfThePaper(self::UID);

        $result = $this->dispatchDocIdEndpoint($action, $source, $key, (string)self::DOCID);

        self::assertSame(200, $result->statusCode());
        self::assertStringContainsString($text, $result->body());
        self::assertSame([], $this->loggedEvents());
    }

    public function testInvitationsOfThePaper(): void
    {
        $this->logInAsSecretary();
        $this->givenPaper();
        $this->givenPageAssets();

        $result = $this->dispatchDocIdEndpoint('displayinvitations', 'param', 'docid', (string)self::DOCID);

        self::assertSame(200, $result->statusCode());
        self::assertStringContainsString('invitereviewer_form_' . self::DOCID, $result->body());
        self::assertSame([], $this->loggedEvents());
        $this->assertNothingWritten();
    }

    public function testReviewerInvitationPage(): void
    {
        $this->logInAsSecretary();
        // The invitation mails are built from the metadata of the paper
        $this->givenPaper(RVID, ['RECORD' => '<record><metadata><oai_dc:dc xmlns:oai_dc="http://www.openarchives.org/OAI/2.0/oai_dc/" xmlns:dc="http://purl.org/dc/elements/1.1/"><dc:title>Paper title</dc:title></oai_dc:dc></metadata></record>'], ['invitation_deadline' => '1 month', 'rating_deadline' => '2 month']);
        $this->givenPageAssets();

        $result = $this->dispatchDocIdEndpoint('invitereviewer', 'post', 'docid', (string)self::DOCID);

        self::assertSame(200, $result->statusCode());
        self::assertSame(self::DOCID, (int)$result->view->paper->getDocid());
        self::assertSame([], $this->loggedEvents());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function invitationPageReferers(): iterable
    {
        yield 'page of this site' => ['/administratepaper/view?id=' . self::DOCID, '/administratepaper/view?id=' . self::DOCID];
        yield 'other site' => ['https://example.org/', '/administratepaper/list'];
        yield 'protocol-relative URL' => ['//example.org/', '/administratepaper/list'];
        yield 'script URL' => ['javascript:alert(1)', '/administratepaper/list'];
        yield 'none' => ['', '/administratepaper/list'];
    }

    #[DataProvider('invitationPageReferers')]
    public function testBackLinkOfTheReviewerInvitationPage(string $referer, string $expected): void
    {
        $this->logInAsSecretary();
        $this->givenPaper(RVID, ['RECORD' => '<record><metadata><oai_dc:dc xmlns:oai_dc="http://www.openarchives.org/OAI/2.0/oai_dc/" xmlns:dc="http://purl.org/dc/elements/1.1/"><dc:title>Paper title</dc:title></oai_dc:dc></metadata></record>'], ['invitation_deadline' => '1 month', 'rating_deadline' => '2 month']);
        $this->givenPageAssets();

        $request = $this->xhrPostRequest(['docid' => (string)self::DOCID, 'referer' => $referer]);
        $result = $this->dispatch(AdministratepaperController::class, 'invitereviewer', $request);

        self::assertSame(200, $result->statusCode());
        self::assertSame($expected, $result->view->referer);
    }

    /**
     * @return iterable<string, array{string, int|null}>
     */
    public static function reinvitedReviewers(): iterable
    {
        yield 'reviewer id' => ['77', 77];
        yield 'none' => ['', null];
        yield 'not an id' => ['77);alert(1', null];
        yield 'negative id' => ['-77', null];
    }

    #[DataProvider('reinvitedReviewers')]
    public function testReviewerInvitedAgainFromTheInvitationPage(string $posted, ?int $expected): void
    {
        $this->logInAsSecretary();
        $this->givenPaper(RVID, ['RECORD' => '<record><metadata><oai_dc:dc xmlns:oai_dc="http://www.openarchives.org/OAI/2.0/oai_dc/" xmlns:dc="http://purl.org/dc/elements/1.1/"><dc:title>Paper title</dc:title></oai_dc:dc></metadata></record>'], ['invitation_deadline' => '1 month', 'rating_deadline' => '2 month']);
        $this->givenPageAssets();

        $request = $this->xhrPostRequest(['docid' => (string)self::DOCID, 'reinvite_uid' => $posted]);
        $result = $this->dispatch(AdministratepaperController::class, 'invitereviewer', $request);

        self::assertSame(200, $result->statusCode());
        self::assertSame($expected, $result->view->js_uid, 'only a reviewer id is written in the script of the page');
    }

    public function testHistoryOfThePaper(): void
    {
        $this->logInAsSecretary();
        $this->givenPaper();

        $result = $this->dispatchDocIdEndpoint('displaylogs', 'param', 'docid', (string)self::DOCID);

        self::assertSame(200, $result->statusCode());
        self::assertSame(self::DOCID, $result->view->docid);
        self::assertSame([], $this->loggedEvents());
    }

    public function testRevisionDeadlineFormOfAPaperUnderRevision(): void
    {
        $this->logInAsSecretary();
        $this->givenPaper(RVID, ['STATUS' => Episciences_Paper::STATUS_WAITING_FOR_MINOR_REVISION]);

        $result = $this->dispatchDocIdEndpoint('revisiondeadlineform', 'post', 'docid', (string)self::DOCID);

        self::assertSame(200, $result->statusCode());
        self::assertSame(self::DOCID, (int)$result->view->paper->getDocid());
        self::assertNotSame('', $result->body());
    }

    public function testRevisionDeadlineFormOfAPaperNotUnderRevision(): void
    {
        $this->logInAsSecretary();
        $this->givenPaper();

        $result = $this->dispatchDocIdEndpoint('revisiondeadlineform', 'post', 'docid', (string)self::DOCID);

        self::assertSame(200, $result->statusCode());
        self::assertSame('', $result->body());
        self::assertSame([], $this->loggedEvents());
    }

    public function testMonitoringDeclineFormForAnEditorOfThePaper(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_EDITOR]);
        $this->givenPaper();
        $this->givenEditorOfThePaper(self::UID);

        $result = $this->dispatchDocIdEndpoint('refusedmonitoringform', 'post', 'docId', (string)self::DOCID);

        self::assertSame(200, $result->statusCode());
        self::assertStringContainsString('<form', $result->body());
    }

    public function testMonitoringDeclineFormForASecretary(): void
    {
        $this->logInAsSecretary();
        $this->givenPaper();

        $result = $this->dispatchDocIdEndpoint('refusedmonitoringform', 'post', 'docId', (string)self::DOCID);

        self::assertSame(200, $result->statusCode());
        self::assertSame('', $result->body(), 'only an editor of the paper may decline to manage it');
        self::assertSame([], $this->loggedEvents());
    }

    public function testEditorsAssignmentForm(): void
    {
        $this->logInAsSecretary();
        $this->givenPaper();

        $result = $this->dispatchDocIdEndpoint('editorsform', 'post', 'docid', (string)self::DOCID);

        self::assertSame(200, $result->statusCode());
        self::assertSame([], $result->view->suggestedEditors);
        self::assertSame([], $this->loggedEvents());
        $this->assertNothingWritten();
    }

    public function testCopyEditorsAssignmentForm(): void
    {
        $this->logInAsSecretary();
        $this->givenPaper();

        $result = $this->dispatchDocIdEndpoint('copyeditorsform', 'post', 'docid', (string)self::DOCID);

        self::assertSame(200, $result->statusCode());
        self::assertSame([], $this->loggedEvents());
        $this->assertNothingWritten();
    }

    /**
     * Volumes 30 (current journal) and 31 (another journal), found only by the queries scoped to their journal
     */
    private function givenVolumes(): void
    {
        $volumes = [
            30 => ['VID' => 30, 'RVID' => RVID, 'POSITION' => 1, 'titles' => '{"en":"<b>Spring</b> issue","fr":"<b>Spring</b> issue"}'],
            31 => ['VID' => 31, 'RVID' => self::OTHER_RVID, 'POSITION' => 1, 'titles' => '{"en":"Other journal issue","fr":"Other journal issue"}'],
            32 => ['VID' => 32, 'RVID' => RVID, 'POSITION' => 2, 'titles' => '{"en":"Summer issue","fr":"Summer issue"}'],
        ];
        $this->db->respondTo('/FROM `VOLUME` WHERE/', static function (string $sql) use ($volumes): array {
            if (preg_match('/VID = (\d+)/', $sql, $vid) !== 1 || !isset($volumes[(int)$vid[1]])) {
                return [];
            }
            $volume = $volumes[(int)$vid[1]];
            $scopedRvid = preg_match('/\bRVID = (\d+)/', $sql, $rvid) === 1 ? (int)$rvid[1] : null;

            return $scopedRvid === null || $scopedRvid === $volume['RVID'] ? [$volume] : [];
        });
    }

    public function testVolumeOfThePaperAfterItsChange(): void
    {
        $this->logInAsSecretary();
        $this->givenPaper(RVID, ['VID' => 30]);
        $this->givenVolumes();

        $request = $this->xhrPostRequest(['docid' => (string)self::DOCID, 'vid' => '30', 'old_vid' => '31']);
        $result = $this->dispatch(AdministratepaperController::class, 'refreshallmastervolumes', $request);

        self::assertSame(200, $result->statusCode());
        $names = $result->json();
        self::assertIsArray($names);
        self::assertSame([(string)self::DOCID], array_map('strval', array_keys($names)), 'the volume of another journal is ignored');
        self::assertStringStartsWith('&lt;b&gt;Spring&lt;/b&gt; issue', $names[(string)self::DOCID]);
        self::assertSame([], $this->loggedEvents());
    }

    public function testDeadlineFormOfAnAssignment(): void
    {
        $this->logInAsSecretary();
        $this->givenAssignment(RVID);
        $this->givenPaper();

        $result = $this->dispatch(AdministratepaperController::class, 'updatedeadline', $this->xhrPostRequest([], false, ['aid' => '5']));

        self::assertSame(200, $result->statusCode());
        self::assertSame([], $this->loggedEvents());
        $this->assertNothingWritten();
    }

    public function testRemovalFormOfAnAssignment(): void
    {
        $this->logInAsSecretary();
        // the reviewer has not been invited again (Episciences_User_AssignmentsManager::hasNewerReviewerAssignment()):
        // registered first, as the rule of givenAssignment() answers every query on USER_ASSIGNMENT
        $this->db->respondTo('/INNER JOIN `USER_ASSIGNMENT` AS `later`/', []);
        $this->givenAssignment(RVID);
        $this->givenPaper();

        $result = $this->dispatch(AdministratepaperController::class, 'removereviewer', $this->xhrPostRequest([], false, ['aid' => '5']));

        self::assertSame(200, $result->statusCode());
        self::assertSame([], $this->loggedEvents());
        $this->assertNothingWritten();
    }

    public function testLogOfThePaper(): void
    {
        $this->logInAsSecretary();
        $this->givenLog(RVID);
        $this->givenPaper();

        $result = $this->dispatch(AdministratepaperController::class, 'log', $this->xhrPostRequest([], false, ['id' => '8']));

        self::assertSame(200, $result->statusCode());
        self::assertSame(8, (int)$result->view->log['logid']);
        self::assertSame([], $this->loggedEvents());
    }

    // ------------------------------------------------------------------
    // Assignments and logs
    // ------------------------------------------------------------------

    /**
     * @return iterable<string, array{string}>
     */
    public static function assignmentEndpoints(): iterable
    {
        yield 'updatedeadline' => ['updatedeadline'];
        yield 'removereviewer' => ['removereviewer'];
    }

    #[DataProvider('assignmentEndpoints')]
    public function testAssignmentOfAnotherJournal(string $action): void
    {
        $this->logInAsSecretary();
        $this->givenAssignment(self::OTHER_RVID);
        $this->givenPaper(self::OTHER_RVID);

        $result = $this->dispatch(AdministratepaperController::class, $action, $this->xhrPostRequest([], false, ['aid' => '5']));

        $this->assertRefused($result, 404);
        self::assertSame([[AccessLog::NOT_FOUND_MASKED, 'assignment_not_in_journal', 5]], $this->loggedEvents('reason', 'aid'));
        foreach ($this->db->selects() as $sql) {
            self::assertStringNotContainsString('`PAPERS`', $sql, 'the paper of a refused assignment is not loaded');
        }
    }

    #[DataProvider('assignmentEndpoints')]
    public function testAssignmentOfAnUnassignedPaper(string $action): void
    {
        $this->logInAs([Episciences_Acl::ROLE_GUEST_EDITOR]);
        $this->givenAssignment(RVID);
        $this->givenPaper();

        $result = $this->dispatch(AdministratepaperController::class, $action, $this->xhrPostRequest([], false, ['aid' => '5']));

        $this->assertRefused($result, 403);
    }

    #[DataProvider('assignmentEndpoints')]
    public function testUnknownAssignment(string $action): void
    {
        $this->logInAsSecretary();

        $result = $this->dispatch(AdministratepaperController::class, $action, $this->xhrPostRequest([], false, ['aid' => '404404']));

        $this->assertRefused($result, 404);
    }

    public function testLogOfAnotherJournal(): void
    {
        $this->logInAsSecretary();
        $this->givenLog(self::OTHER_RVID);
        $this->givenPaper(self::OTHER_RVID);

        $result = $this->dispatch(AdministratepaperController::class, 'log', $this->xhrPostRequest([], false, ['id' => '8']));

        $this->assertRefused($result, 404);
        self::assertSame([[AccessLog::NOT_FOUND_MASKED, 'log_not_in_journal', 8]], $this->loggedEvents('reason', 'log_id'));
        self::assertFalse(isset($result->view->log));
    }

    public function testLogOfAnUnassignedPaper(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_GUEST_EDITOR]);
        $this->givenLog(RVID);
        $this->givenPaper();

        $result = $this->dispatch(AdministratepaperController::class, 'log', $this->xhrPostRequest([], false, ['id' => '8']));

        $this->assertRefused($result, 403);
        self::assertFalse(isset($result->view->log));
    }

    // ------------------------------------------------------------------
    // Status suggestion
    // ------------------------------------------------------------------

    public function testStatusSuggestionFromAGetRequest(): void
    {
        $this->logInAsSecretary();
        $this->givenPaper();

        $result = $this->dispatch(AdministratepaperController::class, 'suggeststatus', $this->getRequest(['id' => (string)self::DOCID]));

        self::assertSame(405, $result->statusCode());
        $this->assertNothingWritten();
    }

    public function testStatusSuggestionWithoutFormToken(): void
    {
        $this->logInAsSecretary();
        $this->givenPaper();

        $request = $this->postRequest(['confirm_accept' => '1', 'comment_accept' => 'ok'])->setQuery(['id' => (string)self::DOCID]);
        $result = $this->dispatch(AdministratepaperController::class, 'suggeststatus', $request);

        self::assertSame('/administratepaper/view?id=' . self::DOCID, $result->redirectUrl());
        $this->assertNothingWritten();
    }

    public function testStatusSuggestionOnAnUnassignedPaper(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_GUEST_EDITOR]);
        $this->givenPaper();

        $request = $this->postRequest(['confirm_accept' => '1', 'comment_accept' => 'ok'])->setQuery(['id' => (string)self::DOCID]);
        $result = $this->dispatch(AdministratepaperController::class, 'suggeststatus', $request);

        self::assertSame('/administratepaper/assigned', $result->redirectUrl(), 'a guest editor is sent back to their assigned papers');
        $flash = Zend_Controller_Action_HelperBroker::getStaticHelper('FlashMessenger');
        self::assertContains(
            "Vous n'avez pas les droits suffisants pour modifier cet article",
            $flash->setNamespace(Ccsd_View_Helper_Message::MSG_ERROR)->getCurrentMessages()
        );
        $flash->clearCurrentMessages();
        $this->assertNothingWritten();
    }

    /**
     * @return iterable<string, array{int, int, string}>
     */
    public static function papersTheSecretaryMayNotChange(): iterable
    {
        yield 'own submission' => [self::AUTHOR_UID, Episciences_Paper::STATUS_SUBMITTED, 'Vous ne pouvez pas modifier un article que vous avez vous-même déposé.'];
        yield 'deleted paper' => [self::UID, Episciences_Paper::STATUS_DELETED, 'Le document demandé a été supprimé par son auteur.'];
        yield 'removed paper' => [self::UID, Episciences_Paper::STATUS_REMOVED, 'Le document demandé a été supprimé par la revue.'];
    }

    #[DataProvider('papersTheSecretaryMayNotChange')]
    public function testStatusSuggestionRefusalNamesItsReason(int $uid, int $status, string $message): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY], $uid);
        $this->givenPaper(RVID, ['STATUS' => $status]);

        $request = $this->postRequest(['confirm_accept' => '1', 'comment_accept' => 'ok'])->setQuery(['id' => (string)self::DOCID]);
        $result = $this->dispatch(AdministratepaperController::class, 'suggeststatus', $request);

        $this->assertSentBackToThePapers($result, $message);
    }

    public function testStatusSuggestionOfAnEditorialTeamMember(): void
    {
        $this->logInAsSecretary();
        $this->givenPaper();
        // The notification of the editorial team looks the journal up by its code
        $this->db->respondTo('/FROM `REVIEW` WHERE \\(CODE = /', [['RVID' => RVID, 'CODE' => 'unittests', 'NAME' => 'Unit tests', 'STATUS' => 1]]);
        // The notification mails link to the paper
        $router = Zend_Controller_Front::getInstance()->getRouter();
        if (!$router->hasRoute('default')) {
            $router->addDefaultRoutes();
        }
        $hash = Episciences_PapersManager::getSuggestStatusForm(self::DOCID)->getElement('csrf_suggeststatus');
        self::assertInstanceOf(Zend_Form_Element_Hash::class, $hash);
        $hash->initCsrfToken();

        $request = $this->postRequest([
            'csrf_suggeststatus' => (string)$hash->getHash(),
            'confirm_accept' => '1',
            'comment_accept' => 'Ready to be accepted',
        ])->setQuery(['id' => (string)self::DOCID]);
        $result = $this->dispatch(AdministratepaperController::class, 'suggeststatus', $request);

        self::assertSame('/administratepaper/view?id=' . self::DOCID, $result->redirectUrl());
        $comments = array_values(array_filter(
            $this->db->inserts(),
            static fn(array $insert): bool => $insert['table'] === T_PAPER_COMMENTS
        ));
        self::assertCount(1, $comments);
        self::assertSame('Ready to be accepted', $comments[0]['values']['MESSAGE']);
        self::assertSame(Episciences_CommentsManager::TYPE_SUGGESTION_ACCEPTATION, (int)$comments[0]['values']['TYPE']);
        self::assertSame(self::DOCID, (int)$comments[0]['values']['DOCID']);
    }

    public function testOpeningTheLogsOfAnUnassignedPaperAsAGuestEditor(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_GUEST_EDITOR]);
        $this->givenPaper();

        $result = $this->dispatch(AdministratepaperController::class, 'displaylogs', $this->getRequest([], ['docid' => (string)self::DOCID]));

        self::assertSame('/administratepaper/assigned', $result->redirectUrl());
        $flash = Zend_Controller_Action_HelperBroker::getStaticHelper('FlashMessenger');
        self::assertContains(
            "Vous n'avez pas les droits suffisants pour accéder à cet article",
            $flash->setNamespace(Ccsd_View_Helper_Message::MSG_ERROR)->getCurrentMessages(),
            'a reading is not refused as a change'
        );
        $flash->clearCurrentMessages();
        $this->assertNothingWritten();
    }

    public function testOpeningTheLogsOfAnUnassignedPaperAsACopyEditor(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_COPY_EDITOR]);
        $this->givenPaper(RVID, [], ['encapsulateCopyEditors' => 1]);

        $result = $this->dispatch(AdministratepaperController::class, 'displaylogs', $this->getRequest([], ['docid' => (string)self::DOCID]));

        self::assertSame('/administratepaper/assigned/ce/1', $result->redirectUrl(), 'a copy editor is sent back to their copy-edited papers');
        Zend_Controller_Action_HelperBroker::getStaticHelper('FlashMessenger')
            ->setNamespace(Ccsd_View_Helper_Message::MSG_ERROR)->clearCurrentMessages();
        $this->assertNothingWritten();
    }

    // ------------------------------------------------------------------
    // Changes
    // ------------------------------------------------------------------

    public function testReportOfAPaperOfAnotherJournal(): void
    {
        $this->logInAsSecretary();
        $this->givenPaper(self::OTHER_RVID);

        $request = $this->postRequest([], true, ['id' => (string)self::DOCID, 'reviewer_uid' => '77']);
        $result = $this->dispatch(AdministratepaperController::class, 'refreshrating', $request);

        $this->assertSentBackToThePapers($result, 'Le document demandé n’existe pas.');
    }

    public function testVersionOfAPaperOfAnotherJournal(): void
    {
        $this->logInAsSecretary();
        $this->givenPaper(self::OTHER_RVID);

        $request = $this->xhrPostRequest(['docid' => (string)self::DOCID, 'latest-repository-version' => '2'], true);
        $result = $this->dispatch(AdministratepaperController::class, 'savenewpostedversion', $request);

        $this->assertRefused($result, 404);
    }

    // ------------------------------------------------------------------
    // Reviewer accounts
    // ------------------------------------------------------------------

    public function testPostedAccount(): void
    {
        $this->logInAsSecretary();
        $this->givenPaper();
        $this->db->respondTo('/stats_invitations_nbr/', [['stats_invitations_nbr' => 3]]);
        $this->db->respondTo('/stats_ratings_nbr/', [['stats_ratings_nbr' => 2]]);
        $this->db->respondTo('/FROM `USER_ROLES`/', [['UID' => 7, 'RVID' => RVID, 'ROLEID' => Episciences_Acl::ROLE_SECRETARY]]);
        $this->db->respondTo('/FROM `USER`/', [[
            'UID' => 7, 'uuid' => '00000000-0000-0000-0000-000000000007', 'LANGUEID' => 'fr', 'SCREEN_NAME' => 'Secretary', 'IS_VALID' => 1,
            'EMAIL' => 'stored-secretary@example.org', 'FIRSTNAME' => 'Stored', 'LASTNAME' => 'Secretary',
        ]]);

        $request = $this->xhrPostRequest([
            'paper_id' => (string)self::DOCID,
            'post' => json_encode([['UID' => 7, 'LASTNAME' => '<b>Doe</b>', 'EMAIL' => 'posted@example.org']], JSON_THROW_ON_ERROR),
            'user_lang' => 'en',
        ]);
        $result = $this->dispatch(AdministratepaperController::class, 'displayccsdusers', $request);

        self::assertSame(200, $result->statusCode());
        self::assertStringNotContainsString('stored-secretary@example.org', $result->body());
        self::assertStringNotContainsString('<b>Doe', $result->body());
        self::assertStringContainsString('&lt;b&gt;Doe&lt;/b&gt;', $result->body());
    }

    public function testPostedAuthorOfThePaperIsNotSuggested(): void
    {
        $this->logInAsSecretary();
        $this->givenPaper();

        $request = $this->xhrPostRequest([
            'paper_id' => (string)self::DOCID,
            'post' => json_encode([['UID' => self::AUTHOR_UID, 'LASTNAME' => 'Author', 'EMAIL' => 'author@example.org']], JSON_THROW_ON_ERROR),
            'user_lang' => 'en',
        ]);
        $result = $this->dispatch(AdministratepaperController::class, 'displayccsdusers', $request);

        self::assertSame(200, $result->statusCode());
        self::assertStringContainsString('Cet article ne peut pas être relu par son auteur', $result->body());
        self::assertStringNotContainsString('author@example.org', $result->body());
    }

    public function testPostedAccountAlreadyInvitedIsNotSuggestedAgain(): void
    {
        $this->logInAsSecretary();
        $this->givenPaper();

        $request = $this->xhrPostRequest([
            'paper_id' => (string)self::DOCID,
            'post' => json_encode([['UID' => 7, 'LASTNAME' => 'Invited', 'EMAIL' => 'invited@example.org']], JSON_THROW_ON_ERROR),
            'ignore_list' => json_encode([7], JSON_THROW_ON_ERROR),
            'is_search_with_mail' => '1',
            'user_lang' => 'en',
        ]);
        $result = $this->dispatch(AdministratepaperController::class, 'displayccsdusers', $request);

        self::assertSame(200, $result->statusCode());
        self::assertStringContainsString('Une invitation de relecture a été envoyée à cet utilisateur', $result->body());
        self::assertStringNotContainsString('invited@example.org', $result->body());
    }

    // ------------------------------------------------------------------
    // Branches of the refactored actions
    // ------------------------------------------------------------------

    /**
     * Runs the callable and returns the messages of the user warnings it raised
     *
     * @return list<string>
     */
    private static function captureUserWarnings(callable $run): array
    {
        $warnings = [];
        set_error_handler(static function (int $level, string $message) use (&$warnings): bool {
            $warnings[] = $message;
            return true;
        }, E_USER_WARNING);
        try {
            $run();
        } finally {
            restore_error_handler();
        }

        return $warnings;
    }

    public function testStatusSuggestionWithoutChoice(): void
    {
        $this->logInAsSecretary();
        $this->givenPaper();
        $hash = Episciences_PapersManager::getSuggestStatusForm(self::DOCID)->getElement('csrf_suggeststatus');
        self::assertInstanceOf(Zend_Form_Element_Hash::class, $hash);
        $hash->initCsrfToken();

        // A comment without the button of its suggestion
        $request = $this->postRequest([
            'csrf_suggeststatus' => (string)$hash->getHash(),
            'comment_accept' => 'Ready to be accepted',
        ])->setQuery(['id' => (string)self::DOCID]);
        $result = $this->dispatch(AdministratepaperController::class, 'suggeststatus', $request);

        self::assertSame('/administratepaper/view?id=' . self::DOCID, $result->redirectUrl());
        $flash = Zend_Controller_Action_HelperBroker::getStaticHelper('FlashMessenger');
        self::assertContains(
            "Une erreur s'est produite pendant l'enregistrement de vos modifications.",
            $flash->setNamespace(Ccsd_View_Helper_Message::MSG_ERROR)->getCurrentMessages()
        );
        $flash->clearCurrentMessages();
        $this->assertNothingWritten();
    }

    public function testRatingRefreshOfAnUnassignedPaperFromAScript(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_GUEST_EDITOR]);
        $this->givenPaper();

        $request = $this->xhrPostRequest([], true, ['id' => (string)self::DOCID, 'reviewer_uid' => '77']);
        $result = $this->dispatch(AdministratepaperController::class, 'refreshrating', $request);

        $this->assertRefused($result, 403);
        $this->assertNothingWritten();
    }

    public function testRatingRefreshWithoutReport(): void
    {
        $this->logInAsSecretary();
        $this->givenPaper();

        $request = $this->xhrPostRequest([], true, ['id' => (string)self::DOCID, 'reviewer_uid' => '77']);
        $result = $this->dispatch(AdministratepaperController::class, 'refreshrating', $request);

        self::assertSame(200, $result->statusCode());
        self::assertNull($result->redirectUrl());
        $this->assertNothingWritten();
    }

    public function testMalformedPostedAccountsAndIgnoreList(): void
    {
        $this->logInAsSecretary();
        $this->givenPaper();

        $request = $this->xhrPostRequest([
            'paper_id' => (string)self::DOCID,
            'post' => '[{"UID": 7',
            'ignore_list' => '[7',
            'is_search_with_mail' => '1',
            'user_lang' => 'en',
        ]);
        $result = null;
        $warnings = self::captureUserWarnings(function () use ($request, &$result): void {
            $result = $this->dispatch(AdministratepaperController::class, 'displayccsdusers', $request);
        });

        self::assertInstanceOf(DispatchResult::class, $result);
        self::assertSame(200, $result->statusCode());
        self::assertCount(2, $warnings, 'the malformed account list and ignore list are both reported');
        self::assertStringContainsString('<p class="alert-warning"></p>', $result->body(), 'no account is suggested');
    }

    public function testPostedAccountAlreadyInvitedFromANameSearch(): void
    {
        $this->logInAsSecretary();
        $this->givenPaper();

        $request = $this->xhrPostRequest([
            'paper_id' => (string)self::DOCID,
            // A posted entry that is not an account is skipped
            'post' => json_encode(['not an account', ['UID' => 7, 'LASTNAME' => 'Invited', 'EMAIL' => 'invited@example.org']], JSON_THROW_ON_ERROR),
            'ignore_list' => json_encode([7], JSON_THROW_ON_ERROR),
            'is_search_with_mail' => '0',
            'user_lang' => 'en',
        ]);
        $result = $this->dispatch(AdministratepaperController::class, 'displayccsdusers', $request);

        self::assertSame(200, $result->statusCode());
        self::assertStringContainsString('même nom et même prénom', $result->body(), 'a name search explains the homonym');
        self::assertStringNotContainsString('invited@example.org', $result->body());
        self::assertStringNotContainsString('not an account', $result->body());
    }

    public function testVolumePositionsAfterAChange(): void
    {
        $this->logInAsSecretary();
        $this->givenPaper(RVID, ['VID' => 30]);
        $this->givenVolumes();
        $positions = [30 => [['POSITION' => 1, 'PAPERID' => self::DOCID]], 32 => [['POSITION' => 1, 'PAPERID' => 40]]];
        $this->db->respondTo('/FROM `VOLUME_PAPER_POSITION`/', static function (string $sql) use ($positions): array {
            return preg_match('/VID = (\d+)/', $sql, $vid) === 1 ? ($positions[(int)$vid[1]] ?? []) : [];
        });

        $request = $this->xhrPostRequest(['docid' => (string)self::DOCID, 'vid' => '30', 'old_vid' => '32']);
        $result = $this->dispatch(AdministratepaperController::class, 'refreshallmastervolumes', $request);

        self::assertSame(200, $result->statusCode());
        $names = $result->json();
        self::assertIsArray($names);
        self::assertStringStartsWith('Summer issue', $names['40'], 'the papers of the former volume are refreshed');
        self::assertStringStartsWith('&lt;b&gt;Spring&lt;/b&gt; issue', $names[(string)self::DOCID]);
    }
}
