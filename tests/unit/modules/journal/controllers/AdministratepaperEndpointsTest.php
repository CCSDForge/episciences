<?php

declare(strict_types=1);

namespace unit\modules\journal\controllers;

use AdministratepaperController;
use Episciences\Security\AccessLog;
use Episciences_Acl;
use Episciences_Paper;
use Episciences_User_AssignmentsManager;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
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

    public static function setUpBeforeClass(): void
    {
        self::loadController('journal', 'AdministratepaperController');
    }

    protected function setUp(): void
    {
        Episciences_User_AssignmentsManager::setCachePool(new ArrayAdapter(0, false));
    }

    protected function tearDown(): void
    {
        Episciences_User_AssignmentsManager::setCachePool(new ArrayAdapter(0, false));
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
        yield 'refreshallmastervolumes' => ['refreshallmastervolumes', 'post', 'docid', '{}'];
        yield 'latestversioneditingform' => ['latestversioneditingform', 'post', 'docid', ''];
        yield 'doiform' => ['doiform', 'post', 'docid', ''];
        yield 'publicationdateform' => ['publicationdateform', 'post', 'docid', ''];
        yield 'revisiondeadlineform' => ['revisiondeadlineform', 'post', 'docid', ''];
        yield 'refusedmonitoringform' => ['refusedmonitoringform', 'post', 'docId', ''];
        yield 'editorsform' => ['editorsform', 'post', 'docid', ''];
        yield 'copyeditorsform' => ['copyeditorsform', 'post', 'docid', ''];
    }

    private function dispatchDocIdEndpoint(string $action, string $source, string $key, mixed $docId): DispatchResult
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

        $this->assertRefused($result, 403);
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

        $this->assertRefused($result, 404);
    }

    public function testVersionOfAPaperOfAnotherJournal(): void
    {
        $this->logInAsSecretary();
        $this->givenPaper(self::OTHER_RVID);

        $request = $this->postRequest(['docid' => (string)self::DOCID, 'latest-repository-version' => '2'], true);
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
}
