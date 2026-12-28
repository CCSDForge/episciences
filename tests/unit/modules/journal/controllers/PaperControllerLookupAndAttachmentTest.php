<?php

declare(strict_types=1);

namespace unit\modules\journal\controllers;

use Episciences\Security\AccessLog;
use Episciences_Acl;
use Episciences_CommentsManager;
use Episciences_Paper;
use Episciences_Paper_Conflict;
use Episciences_Rating_Criterion;
use Episciences_Rating_Report;
use Episciences_Review;
use Episciences_User_Assignment;
use Episciences_User_AssignmentsManager;
use PaperController;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\DataProviderExternal;
use ReflectionProperty;
use unit\library\Episciences\Security\SecurityLogCaptureTrait;
use unit\modules\ControllerTestCase;
use unit\modules\support\EditorialScopeCases;
use Zend_Controller_Front;
use Zend_Registry;

require_once APPLICATION_PATH . '/modules/journal/controllers/PaperController.php';

/**
 * Behavioral tests for PaperController lookup, rating-attachment deletion and
 * revision-answer redirection endpoints.
 */
final class PaperControllerLookupAndAttachmentTest extends ControllerTestCase
{
    use SecurityLogCaptureTrait;

    private const int DOCID = 100;
    private const int LATEST_DOCID = 150;
    private const int OWNER_UID = 1111;
    private const int COAUTHOR_UID = 2222;
    private const int REVIEWER_UID = 3333;
    private const int ASSIGNED_EDITOR_UID = 5555;
    private const int ASSIGNED_COPY_EDITOR_UID = 6666;
    private const int PCID = 7001;

    /** @var array<int, list<array{uid: int, role: string, status: string}>> */
    private array $assignmentsByItem = [];

    /** @var list<array{by: int, answer: string}> */
    private array $conflicts = [];

    protected function setUp(): void
    {
        Episciences_CommentsManager::getCachePool()->clear();
        Episciences_User_AssignmentsManager::getCachePool()->clear();
        self::seedMapperCache();
        $router = Zend_Controller_Front::getInstance()->getRouter();
        if (!$router->hasRoute('default')) {
            $router->addDefaultRoutes();
        }
        LookupAttachmentTestReport::reset();
        $this->assignmentsByItem = [];
        $this->conflicts = [];
        $this->requestToken();
    }

    protected function tearDown(): void
    {
        self::clearMapperCache();
        Episciences_User_AssignmentsManager::getCachePool()->clear();
        LookupAttachmentTestReport::cleanTempFiles();
        LookupAttachmentTestReport::reset();
    }

    // ==================================================================
    // ajaxgetlastpaperidAction
    // ==================================================================

    public function testPaperLookupRequiresXmlHttpRequest(): void
    {
        $this->givenJournal();
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);

        $request = $this->postRequest(['id' => (string)self::DOCID, 'from' => '']);
        $result = $this->dispatch(PaperController::class, 'ajaxgetlastpaperid', $request);

        self::assertSame(404, $result->statusCode());
        self::assertSame([], $this->db->selects());
    }

    public function testPaperLookupRequiresPostRequest(): void
    {
        $this->givenJournal();
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);

        $request = $this->getRequest(['id' => (string)self::DOCID]);
        $request->setHeader('X-Requested-With', 'XMLHttpRequest');
        $result = $this->dispatch(PaperController::class, 'ajaxgetlastpaperid', $request);

        self::assertSame(405, $result->statusCode());
        $payload = $result->json();
        self::assertSame(0, $payload['docid'] ?? null);
        self::assertSame([], $this->db->selects());
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function invalidLookupIds(): iterable
    {
        yield 'zero' => ['0'];
        yield 'negative' => ['-1'];
        yield 'non numeric' => ['abc'];
        yield 'array' => [[(string)self::DOCID]];
    }

    #[DataProvider('invalidLookupIds')]
    public function testPaperLookupWithInvalidIdReturnsMaskedNotFound(mixed $id): void
    {
        $this->givenJournal();
        $this->logInAs([Episciences_Acl::ROLE_MEMBER]);

        $request = $this->ajaxPost(['id' => $id, 'from' => 'my_submissions']);
        $result = $this->dispatch(PaperController::class, 'ajaxgetlastpaperid', $request);

        self::assertSame(404, $result->statusCode());
        $payload = $result->json();
        self::assertSame(0, $payload['docid'] ?? null);
        self::assertArrayHasKey('error', $payload);
        self::assertSame([[AccessLog::NOT_FOUND_MASKED, 'paper_not_in_journal']], $this->loggedEvents());
        self::assertSame([], $this->db->selects());
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function invalidOrigins(): iterable
    {
        yield 'unknown string' => ['other_list'];
        yield 'array' => [['my_submissions']];
    }

    #[DataProvider('invalidOrigins')]
    public function testPaperLookupWithUnknownOriginReturnsMaskedNotFound(mixed $origin): void
    {
        $this->givenJournal();
        $this->givenLookupPaper();
        $this->logInAs([Episciences_Acl::ROLE_MEMBER], self::OWNER_UID);

        $request = $this->ajaxPost(['id' => (string)self::DOCID, 'from' => $origin]);
        $result = $this->dispatch(PaperController::class, 'ajaxgetlastpaperid', $request);

        self::assertSame(404, $result->statusCode());
        self::assertSame([[AccessLog::NOT_FOUND_MASKED, 'paper_not_in_journal']], $this->loggedEvents());
        self::assertSame([], $this->db->selects());
    }

    public function testPaperLookupProducesIdenticalNotFoundResponseForUnknownOtherJournalAndUnrelatedMember(): void
    {
        // Unknown paper
        $this->givenJournal();
        $this->givenLookupPaper(paperPresent: false);
        $this->logInAs([Episciences_Acl::ROLE_MEMBER]);
        $unknownResult = $this->dispatch(
            PaperController::class,
            'ajaxgetlastpaperid',
            $this->ajaxPost(['id' => (string)self::DOCID, 'from' => ''])
        );
        self::assertSame(404, $unknownResult->statusCode());

        // Paper in another journal
        $this->givenJournal();
        $this->givenLookupPaper(rvid: RVID + 1);
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $otherJournalResult = $this->dispatch(
            PaperController::class,
            'ajaxgetlastpaperid',
            $this->ajaxPost(['id' => (string)self::DOCID, 'from' => ''])
        );
        self::assertSame(404, $otherJournalResult->statusCode());
        $this->assertPaperQueriesScopedToCurrentJournal();

        // Plain member without any relation to an existing paper in the current journal
        foreach (['', 'my_submissions', 'assigned_articles'] as $origin) {
            $this->givenJournal();
            $this->givenLookupPaper();
            $this->logInAs([Episciences_Acl::ROLE_MEMBER]);
            $memberResult = $this->dispatch(
                PaperController::class,
                'ajaxgetlastpaperid',
                $this->ajaxPost(['id' => (string)self::DOCID, 'from' => $origin])
            );

            self::assertSame(404, $memberResult->statusCode());
            self::assertSame(
                $unknownResult->json()['error'] ?? null,
                $memberResult->json()['error'] ?? null,
                "Origin '$origin' must emit the exact same error message as an unknown paper"
            );
            self::assertSame(
                $otherJournalResult->json()['error'] ?? null,
                $memberResult->json()['error'] ?? null
            );
        }
    }

    public function testPaperLookupDeniesUnassignedEditorWhenEditorsAreEncapsulated(): void
    {
        $this->givenJournal([Episciences_Review::SETTING_ENCAPSULATE_EDITORS => '1']);
        $this->givenLookupPaper();
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_EDITOR]);

        $result = $this->dispatch(
            PaperController::class,
            'ajaxgetlastpaperid',
            $this->ajaxPost(['id' => (string)self::DOCID, 'from' => ''])
        );

        self::assertSame(404, $result->statusCode());
        self::assertSame([[AccessLog::NOT_FOUND_MASKED, 'paper_lookup_not_allowed']], $this->loggedEvents());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function editorialOrigins(): iterable
    {
        yield 'manage' => [''];
        yield 'assigned articles' => ['assigned_articles'];
    }

    #[DataProvider('editorialOrigins')]
    public function testPaperLookupDeniesUnassignedGuestEditor(string $origin): void
    {
        $this->givenJournal();
        $this->givenLookupPaper();
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_GUEST_EDITOR]);

        $result = $this->dispatch(
            PaperController::class,
            'ajaxgetlastpaperid',
            $this->ajaxPost(['id' => (string)self::DOCID, 'from' => $origin])
        );

        self::assertSame(404, $result->statusCode());
        self::assertSame([[AccessLog::NOT_FOUND_MASKED, 'paper_lookup_not_allowed']], $this->loggedEvents());
    }

    public function testPaperLookupDeniesSecretaryWithDeclaredConflict(): void
    {
        $this->givenJournal([Episciences_Review::SETTING_SYSTEM_IS_COI_ENABLED => '1']);
        $this->conflicts[] = [
            'by' => self::UID,
            'answer' => Episciences_Paper_Conflict::AVAILABLE_ANSWER['yes'],
        ];
        $this->givenLookupPaper();
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_SECRETARY]);

        $result = $this->dispatch(
            PaperController::class,
            'ajaxgetlastpaperid',
            $this->ajaxPost(['id' => (string)self::DOCID, 'from' => ''])
        );

        self::assertSame(404, $result->statusCode());
        self::assertSame([[AccessLog::NOT_FOUND_MASKED, 'paper_lookup_not_allowed']], $this->loggedEvents());
    }

    public function testPaperLookupAllowsSecretaryWithUnansweredConflictToReachViewFlow(): void
    {
        $this->givenJournal([Episciences_Review::SETTING_SYSTEM_IS_COI_ENABLED => '1']);
        $this->givenLookupPaper();
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_SECRETARY]);

        $result = $this->dispatch(
            PaperController::class,
            'ajaxgetlastpaperid',
            $this->ajaxPost(['id' => (string)self::DOCID, 'from' => ''])
        );

        self::assertSame(200, $result->statusCode());
        $payload = $result->json();
        self::assertSame(self::LATEST_DOCID, $payload['docid'] ?? null);
        self::assertSame('administratepaper', $payload['controller'] ?? null);
    }

    public function testPaperLookupAllowsOwnerAndCoAuthorFromMySubmissions(): void
    {
        $this->givenJournal();
        $this->assignmentsByItem[self::DOCID][] = [
            'uid' => self::COAUTHOR_UID,
            'role' => Episciences_Acl::ROLE_CO_AUTHOR,
            'status' => Episciences_User_Assignment::STATUS_ACTIVE,
        ];
        $this->givenLookupPaper();

        // Submitter
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_AUTHOR], self::OWNER_UID);
        $ownerResult = $this->dispatch(
            PaperController::class,
            'ajaxgetlastpaperid',
            $this->ajaxPost(['id' => (string)self::DOCID, 'from' => 'my_submissions'])
        );
        self::assertSame(200, $ownerResult->statusCode());
        self::assertSame(self::LATEST_DOCID, $ownerResult->json()['docid'] ?? null);
        self::assertSame('paper', $ownerResult->json()['controller'] ?? null);

        // Co-author
        Episciences_User_AssignmentsManager::getCachePool()->clear();
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_AUTHOR], self::COAUTHOR_UID);
        $coAuthorResult = $this->dispatch(
            PaperController::class,
            'ajaxgetlastpaperid',
            $this->ajaxPost(['id' => (string)self::DOCID, 'from' => 'my_submissions'])
        );
        self::assertSame(200, $coAuthorResult->statusCode());
        self::assertSame(self::LATEST_DOCID, $coAuthorResult->json()['docid'] ?? null);
        self::assertSame('paper', $coAuthorResult->json()['controller'] ?? null);
    }

    public function testPaperLookupAllowsAssignedEditorOnLatestVersionFromAssignedArticles(): void
    {
        $this->givenJournal([Episciences_Review::SETTING_ENCAPSULATE_EDITORS => '1']);
        $this->assignmentsByItem[self::LATEST_DOCID][] = [
            'uid' => self::ASSIGNED_EDITOR_UID,
            'role' => Episciences_Acl::ROLE_EDITOR,
            'status' => Episciences_User_Assignment::STATUS_ACTIVE,
        ];
        $this->givenLookupPaper();
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_EDITOR], self::ASSIGNED_EDITOR_UID);

        $result = $this->dispatch(
            PaperController::class,
            'ajaxgetlastpaperid',
            $this->ajaxPost(['id' => (string)self::DOCID, 'from' => 'assigned_articles'])
        );

        self::assertSame(200, $result->statusCode());
        self::assertSame(self::LATEST_DOCID, $result->json()['docid'] ?? null);
        self::assertSame('administratepaper', $result->json()['controller'] ?? null);
        $this->assertPaperQueriesScopedToCurrentJournal();
    }

    public function testPaperLookupAllowsAssignedCopyEditorFromAssignedArticles(): void
    {
        $this->givenJournal([Episciences_Review::SETTING_ENCAPSULATE_EDITORS => '1']);
        $this->assignmentsByItem[self::DOCID][] = [
            'uid' => self::ASSIGNED_COPY_EDITOR_UID,
            'role' => Episciences_Acl::ROLE_COPY_EDITOR,
            'status' => Episciences_User_Assignment::STATUS_ACTIVE,
        ];
        $this->givenLookupPaper();
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_COPY_EDITOR], self::ASSIGNED_COPY_EDITOR_UID);

        $result = $this->dispatch(
            PaperController::class,
            'ajaxgetlastpaperid',
            $this->ajaxPost(['id' => (string)self::DOCID, 'from' => 'assigned_articles'])
        );

        self::assertSame(200, $result->statusCode());
        self::assertSame(self::LATEST_DOCID, $result->json()['docid'] ?? null);
        self::assertSame('administratepaper', $result->json()['controller'] ?? null);
    }

    public function testPaperLookupAllowsSecretaryFromManage(): void
    {
        $this->givenJournal();
        $this->givenLookupPaper();
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_SECRETARY]);

        $result = $this->dispatch(
            PaperController::class,
            'ajaxgetlastpaperid',
            $this->ajaxPost(['id' => (string)self::DOCID, 'from' => ''])
        );

        self::assertSame(200, $result->statusCode());
        self::assertSame(self::LATEST_DOCID, $result->json()['docid'] ?? null);
        self::assertSame('administratepaper', $result->json()['controller'] ?? null);
    }

    /**
     * @param list<string> $roles
     */
    #[DataProviderExternal(EditorialScopeCases::class, 'roles')]
    public function testPaperLookupFromManageFollowsTheEditorialScope(array $roles, string $encapsulateEditors, bool $expected): void
    {
        $this->givenJournal([Episciences_Review::SETTING_ENCAPSULATE_EDITORS => $encapsulateEditors]);
        $this->givenLookupPaper();
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, ...$roles]);

        $result = $this->dispatch(
            PaperController::class,
            'ajaxgetlastpaperid',
            $this->ajaxPost(['id' => (string)self::DOCID, 'from' => ''])
        );

        self::assertSame($expected ? 200 : 404, $result->statusCode());
    }

    public function testPaperLookupRestrictsTheEditorsWhenTheJournalIsNotFound(): void
    {
        $this->givenLookupPaper();
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_EDITOR]);

        $result = $this->dispatch(
            PaperController::class,
            'ajaxgetlastpaperid',
            $this->ajaxPost(['id' => (string)self::DOCID, 'from' => ''])
        );

        self::assertSame(404, $result->statusCode());
        self::assertSame([[AccessLog::NOT_FOUND_MASKED, 'paper_lookup_not_allowed']], $this->loggedEvents());
    }

    // ==================================================================
    // deleteattachmentreportAction
    // ==================================================================

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function invalidAttachmentParameters(): iterable
    {
        yield 'zero docid' => [['docid' => '0', 'uid' => '3333', 'cid' => 'item_0', 'file' => 'report.pdf']];
        yield 'negative docid' => [['docid' => '-5', 'uid' => '3333', 'cid' => 'item_0', 'file' => 'report.pdf']];
        yield 'non-numeric docid' => [['docid' => 'abc', 'uid' => '3333', 'cid' => 'item_0', 'file' => 'report.pdf']];
        yield 'array docid' => [['docid' => ['100'], 'uid' => '3333', 'cid' => 'item_0', 'file' => 'report.pdf']];
        yield 'zero uid' => [['docid' => '100', 'uid' => '0', 'cid' => 'item_0', 'file' => 'report.pdf']];
        yield 'non-numeric uid' => [['docid' => '100', 'uid' => 'abc', 'cid' => 'item_0', 'file' => 'report.pdf']];
        yield 'array uid' => [['docid' => '100', 'uid' => ['3333'], 'cid' => 'item_0', 'file' => 'report.pdf']];
        yield 'array cid' => [['docid' => '100', 'uid' => '3333', 'cid' => ['item_0'], 'file' => 'report.pdf']];
        yield 'single dot filename' => [['docid' => '100', 'uid' => '3333', 'cid' => 'item_0', 'file' => '.']];
        yield 'double dot filename' => [['docid' => '100', 'uid' => '3333', 'cid' => 'item_0', 'file' => '..']];
    }

    /**
     * @param array<string, mixed> $params
     */
    #[DataProvider('invalidAttachmentParameters')]
    public function testAttachmentDeletionShortCircuitsOnMalformedParameters(array $params): void
    {
        $this->givenJournal();
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_SECRETARY]);

        $request = $this->postRequest([], true, $params);
        $result = $this->dispatch(LookupAttachmentTestController::class, 'deleteattachmentreport', $request);

        self::assertSame('/paper/ratings/rv-code/dev', $result->redirectUrl());
        self::assertSame([], $this->db->selects());
    }

    public function testAttachmentDeletionMasksPaperOfAnotherJournal(): void
    {
        $this->givenJournal();
        $this->givenAttachmentPaper(rvid: RVID + 1);
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_SECRETARY]);
        $filePath = LookupAttachmentTestReport::storeWithFile(self::DOCID, self::REVIEWER_UID, 'item_0', 'report.pdf');

        $result = $this->dispatch(
            LookupAttachmentTestController::class,
            'deleteattachmentreport',
            $this->attachmentPost(self::DOCID, self::REVIEWER_UID, 'item_0', 'report.pdf')
        );

        self::assertSame('/paper/ratings/rv-code/dev', $result->redirectUrl());
        self::assertSame([[AccessLog::NOT_FOUND_MASKED, 'paper_not_in_journal']], $this->loggedEvents());
        self::assertFileExists($filePath);
        self::assertSame(0, LookupAttachmentTestReport::$saved);
        $this->assertPaperQueriesScopedToCurrentJournal();
    }

    public function testAttachmentDeletionRefusesDeletedOrRemovedPaper(): void
    {
        $this->givenJournal();
        $this->givenAttachmentPaper(status: Episciences_Paper::STATUS_DELETED);
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_SECRETARY]);
        $filePath = LookupAttachmentTestReport::storeWithFile(self::DOCID, self::REVIEWER_UID, 'item_0', 'report.pdf');

        $result = $this->dispatch(
            LookupAttachmentTestController::class,
            'deleteattachmentreport',
            $this->attachmentPost(self::DOCID, self::REVIEWER_UID, 'item_0', 'report.pdf')
        );

        self::assertSame('/', $result->redirectUrl());
        self::assertSame([[AccessLog::ACCESS_REDIRECTED, 'paper_deleted_or_removed']], $this->loggedEvents());
        self::assertFileExists($filePath);
        self::assertSame(0, LookupAttachmentTestReport::$saved);
    }

    public function testAttachmentDeletionRefusesPaperContributorEvenWithSecretaryRole(): void
    {
        $this->givenJournal();
        $this->assignmentsByItem[self::DOCID][] = [
            'uid' => self::REVIEWER_UID,
            'role' => Episciences_User_Assignment::ROLE_REVIEWER,
            'status' => Episciences_User_Assignment::STATUS_ACTIVE,
        ];
        $this->givenAttachmentPaper(ownerUid: self::UID);
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_SECRETARY], self::UID);
        $filePath = LookupAttachmentTestReport::storeWithFile(self::DOCID, self::REVIEWER_UID, 'item_0', 'report.pdf');

        $result = $this->dispatch(
            LookupAttachmentTestController::class,
            'deleteattachmentreport',
            $this->attachmentPost(self::DOCID, self::REVIEWER_UID, 'item_0', 'report.pdf')
        );

        self::assertSame('/paper/rating?id=' . self::DOCID, $result->redirectUrl());
        self::assertSame([[AccessLog::ACCESS_REDIRECTED, 'author_or_co_author']], $this->loggedEvents());
        self::assertFileExists($filePath);
        self::assertSame(0, LookupAttachmentTestReport::$saved);
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function conflictTargetUids(): iterable
    {
        yield 'another reviewer attachment' => [self::REVIEWER_UID];
        yield 'own attachment' => [self::UID];
    }

    #[DataProvider('conflictTargetUids')]
    public function testAttachmentDeletionRefusesEditorialUserWithConflictOfInterest(int $targetUid): void
    {
        $this->givenJournal([Episciences_Review::SETTING_SYSTEM_IS_COI_ENABLED => '1']);
        $this->assignmentsByItem[self::DOCID][] = [
            'uid' => self::REVIEWER_UID,
            'role' => Episciences_User_Assignment::ROLE_REVIEWER,
            'status' => Episciences_User_Assignment::STATUS_ACTIVE,
        ];
        $this->assignmentsByItem[self::DOCID][] = [
            'uid' => self::UID,
            'role' => Episciences_User_Assignment::ROLE_REVIEWER,
            'status' => Episciences_User_Assignment::STATUS_ACTIVE,
        ];
        $this->conflicts[] = [
            'by' => self::UID,
            'answer' => Episciences_Paper_Conflict::AVAILABLE_ANSWER['yes'],
        ];
        $this->givenAttachmentPaper();
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_SECRETARY], self::UID);

        $filePath = LookupAttachmentTestReport::storeWithFile(self::DOCID, $targetUid, 'item_0', 'report.pdf');
        $result = $this->dispatch(
            LookupAttachmentTestController::class,
            'deleteattachmentreport',
            $this->attachmentPost(self::DOCID, $targetUid, 'item_0', 'report.pdf')
        );

        self::assertSame('/paper/rating?id=' . self::DOCID, $result->redirectUrl());
        self::assertSame([[AccessLog::ACCESS_REDIRECTED, 'conflict_of_interest']], $this->loggedEvents());
        self::assertFileExists($filePath);
        self::assertSame(0, LookupAttachmentTestReport::$saved);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function encapsulatedEditorialRoles(): iterable
    {
        yield 'editor' => [Episciences_Acl::ROLE_EDITOR, 'paper_permissions'];
        yield 'guest editor' => [Episciences_Acl::ROLE_GUEST_EDITOR, 'editorial_role_required'];
    }

    #[DataProvider('encapsulatedEditorialRoles')]
    public function testAttachmentDeletionRefusesEncapsulatedUnassignedEditorAndGuestEditor(
        string $role,
        string $expectedReason,
    ): void {
        $this->givenJournal([Episciences_Review::SETTING_ENCAPSULATE_EDITORS => '1']);
        $this->assignmentsByItem[self::DOCID][] = [
            'uid' => self::REVIEWER_UID,
            'role' => Episciences_User_Assignment::ROLE_REVIEWER,
            'status' => Episciences_User_Assignment::STATUS_ACTIVE,
        ];
        $this->givenAttachmentPaper();
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, $role]);
        $filePath = LookupAttachmentTestReport::storeWithFile(self::DOCID, self::REVIEWER_UID, 'item_0', 'report.pdf');

        $result = $this->dispatch(
            LookupAttachmentTestController::class,
            'deleteattachmentreport',
            $this->attachmentPost(self::DOCID, self::REVIEWER_UID, 'item_0', 'report.pdf')
        );

        self::assertSame('/paper/rating?id=' . self::DOCID, $result->redirectUrl());
        self::assertSame([[AccessLog::ACCESS_REDIRECTED, $expectedReason]], $this->loggedEvents());
        self::assertFileExists($filePath);
        self::assertSame(0, LookupAttachmentTestReport::$saved);
    }

    public function testAttachmentDeletionRefusesReviewerNotAssignedToPaper(): void
    {
        $this->givenJournal();
        $this->givenAttachmentPaper();
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_REVIEWER], self::REVIEWER_UID);
        $filePath = LookupAttachmentTestReport::storeWithFile(self::DOCID, self::REVIEWER_UID, 'item_0', 'report.pdf');

        $result = $this->dispatch(
            LookupAttachmentTestController::class,
            'deleteattachmentreport',
            $this->attachmentPost(self::DOCID, self::REVIEWER_UID, 'item_0', 'report.pdf')
        );

        self::assertSame('/paper/rating?id=' . self::DOCID, $result->redirectUrl());
        self::assertSame([[AccessLog::ACCESS_REDIRECTED, 'assigned_reviewer_required']], $this->loggedEvents());
        self::assertFileExists($filePath);
        self::assertSame(0, LookupAttachmentTestReport::$saved);
    }

    public function testAttachmentDeletionIgnoresFileNotMatchingCriterionAttachment(): void
    {
        $this->givenJournal();
        $this->assignmentsByItem[self::DOCID][] = [
            'uid' => self::REVIEWER_UID,
            'role' => Episciences_User_Assignment::ROLE_REVIEWER,
            'status' => Episciences_User_Assignment::STATUS_ACTIVE,
        ];
        $this->givenAttachmentPaper();
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_REVIEWER], self::REVIEWER_UID);

        // Store criterion attachment 'expected.pdf', but create another file 'unrelated.txt' in the report directory
        LookupAttachmentTestReport::storeWithFile(self::DOCID, self::REVIEWER_UID, 'item_0', 'expected.pdf');
        $otherFile = LookupAttachmentTestReport::createAuxiliaryFile('unrelated.txt');

        $result = $this->dispatch(
            LookupAttachmentTestController::class,
            'deleteattachmentreport',
            $this->attachmentPost(self::DOCID, self::REVIEWER_UID, 'item_0', 'unrelated.txt')
        );

        self::assertSame('/paper/rating?id=' . self::DOCID, $result->redirectUrl());
        self::assertFileExists($otherFile);
        self::assertSame(0, LookupAttachmentTestReport::$saved);
    }

    public function testAttachmentDeletionWhenFileIsMissingOnDiskDoesNotSaveReport(): void
    {
        $this->givenJournal();
        $this->assignmentsByItem[self::DOCID][] = [
            'uid' => self::REVIEWER_UID,
            'role' => Episciences_User_Assignment::ROLE_REVIEWER,
            'status' => Episciences_User_Assignment::STATUS_ACTIVE,
        ];
        $this->givenAttachmentPaper();
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_REVIEWER], self::REVIEWER_UID);

        $filePath = LookupAttachmentTestReport::storeWithFile(self::DOCID, self::REVIEWER_UID, 'item_0', 'missing.pdf');
        unlink($filePath);

        $result = $this->dispatch(
            LookupAttachmentTestController::class,
            'deleteattachmentreport',
            $this->attachmentPost(self::DOCID, self::REVIEWER_UID, 'item_0', 'missing.pdf')
        );

        self::assertSame('/paper/rating?id=' . self::DOCID, $result->redirectUrl());
        self::assertSame(0, LookupAttachmentTestReport::$saved);
    }

    public function testAssignedReviewerDeletesOwnMatchingAttachment(): void
    {
        $this->givenJournal();
        $this->assignmentsByItem[self::DOCID][] = [
            'uid' => self::REVIEWER_UID,
            'role' => Episciences_User_Assignment::ROLE_REVIEWER,
            'status' => Episciences_User_Assignment::STATUS_ACTIVE,
        ];
        $this->givenAttachmentPaper();
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_REVIEWER], self::REVIEWER_UID);
        $filePath = LookupAttachmentTestReport::storeWithFile(self::DOCID, self::REVIEWER_UID, 'item_0', 'report.pdf');

        $result = $this->dispatch(
            LookupAttachmentTestController::class,
            'deleteattachmentreport',
            $this->attachmentPost(self::DOCID, self::REVIEWER_UID, 'item_0', 'report.pdf')
        );

        self::assertSame('/paper/rating?id=' . self::DOCID, $result->redirectUrl());
        self::assertFileDoesNotExist($filePath);
        self::assertSame(1, LookupAttachmentTestReport::$saved);
        $report = LookupAttachmentTestReport::stored(self::REVIEWER_UID);
        self::assertNotNull($report);
        self::assertSame('', $report->getCriterion(0)?->getAttachment());
    }

    public function testSecretaryWhoIsNotReviewerDeletesAttachmentOfOwnRating(): void
    {
        $this->givenJournal();
        $this->givenAttachmentPaper();
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_SECRETARY], self::UID);
        $filePath = LookupAttachmentTestReport::storeWithFile(self::DOCID, self::UID, 'item_0', 'report.pdf');

        $result = $this->dispatch(
            LookupAttachmentTestController::class,
            'deleteattachmentreport',
            $this->attachmentPost(self::DOCID, self::UID, 'item_0', 'report.pdf')
        );

        self::assertSame('/paper/rating?id=' . self::DOCID . '&reviewer_uid=' . self::UID, $result->redirectUrl());
        self::assertSame([], $this->loggedEvents());
        self::assertFileDoesNotExist($filePath);
        self::assertSame(1, LookupAttachmentTestReport::$saved);
    }

    public function testSecretaryDeletesAssignedReviewerMatchingAttachment(): void
    {
        $this->givenJournal();
        $this->assignmentsByItem[self::DOCID][] = [
            'uid' => self::REVIEWER_UID,
            'role' => Episciences_User_Assignment::ROLE_REVIEWER,
            'status' => Episciences_User_Assignment::STATUS_ACTIVE,
        ];
        $this->givenAttachmentPaper();
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_SECRETARY]);
        $filePath = LookupAttachmentTestReport::storeWithFile(self::DOCID, self::REVIEWER_UID, 'item_0', 'report.pdf');

        $result = $this->dispatch(
            LookupAttachmentTestController::class,
            'deleteattachmentreport',
            $this->attachmentPost(self::DOCID, self::REVIEWER_UID, 'item_0', 'report.pdf')
        );

        self::assertSame('/paper/rating?id=' . self::DOCID . '&reviewer_uid=' . self::REVIEWER_UID, $result->redirectUrl());
        self::assertFileDoesNotExist($filePath);
        self::assertSame(1, LookupAttachmentTestReport::$saved);
    }

    // ==================================================================
    // saveanswerAction & savetmpversionAction redirects
    // ==================================================================

    /**
     * @return iterable<string, array{string, mixed}>
     */
    public static function invalidAnswerDocIds(): iterable
    {
        yield 'saveanswer with suffix' => ['saveanswer', '100/../../other'];
        yield 'saveanswer non-numeric' => ['saveanswer', '100abc'];
        yield 'saveanswer array' => ['saveanswer', ['100']];
        yield 'savetmpversion with suffix' => ['savetmpversion', '100/../../other'];
        yield 'savetmpversion non-numeric' => ['savetmpversion', '100abc'];
        yield 'savetmpversion array' => ['savetmpversion', ['100']];
    }

    #[DataProvider('invalidAnswerDocIds')]
    public function testAnswerSavesRefuseNonIntegerDocIdBeforeQueryingPapers(string $action, mixed $rawDocId): void
    {
        $this->givenJournal();
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_AUTHOR], self::OWNER_UID);

        $request = $this->postRequest(['comment' => 'answer'])->setQuery([
            'docid' => $rawDocId,
            'pcid' => (string)self::PCID,
        ]);
        $result = $this->dispatch(PaperController::class, $action, $request);

        self::assertSame(403, $result->statusCode());
        self::assertNull($result->redirectUrl());
        self::assertSame([], $this->db->selects());
    }

    /**
     * @return iterable<string, array{string, mixed}>
     */
    public static function invalidAnswerPcIds(): iterable
    {
        yield 'saveanswer non-numeric' => ['saveanswer', '7001abc'];
        yield 'saveanswer array' => ['saveanswer', ['7001']];
        yield 'savetmpversion non-numeric' => ['savetmpversion', '7001abc'];
        yield 'savetmpversion array' => ['savetmpversion', ['7001']];
    }

    #[DataProvider('invalidAnswerPcIds')]
    public function testAnswerSavesRefuseNonIntegerPcidWithoutQueryingComments(string $action, mixed $rawPcId): void
    {
        $this->givenRevisionPaper();
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_AUTHOR], self::OWNER_UID);

        $request = $this->postRequest(['comment' => 'answer'])->setQuery([
            'docid' => (string)self::DOCID,
            'pcid' => $rawPcId,
        ]);
        $result = $this->dispatch(PaperController::class, $action, $request);

        self::assertSame(403, $result->statusCode());
        $commentLookupQueries = array_filter(
            $this->db->selects(),
            static fn(string $sql): bool => str_contains($sql, 'FROM `' . T_PAPER_COMMENTS . '`') && str_contains($sql, 'PCID =')
        );
        self::assertSame([], $commentLookupQueries);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function answerActions(): iterable
    {
        yield 'saveanswer' => ['saveanswer'];
        yield 'savetmpversion' => ['savetmpversion'];
    }

    #[DataProvider('answerActions')]
    public function testAnswerSaveRedirectsUseLoadedPaperDocIdOnTokenFailure(string $action): void
    {
        $this->givenRevisionPaper();
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_AUTHOR], self::OWNER_UID);
        $this->requestToken();

        $request = $this->postRequest(['comment' => 'answer', 'csrf_token' => 'invalid-token'], false)->setQuery([
            'docid' => (string)self::DOCID,
            'pcid' => (string)self::PCID,
        ]);
        $result = $this->dispatch(PaperController::class, $action, $request);

        self::assertSame('/paper/view?id=' . self::DOCID, $result->redirectUrl());
        $this->assertPaperQueriesScopedToCurrentJournal();
    }

    public function testSaveanswerFallbackRedirectUsesLoadedPaperDocId(): void
    {
        $this->givenRevisionPaper();
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_AUTHOR], self::OWNER_UID);

        $request = $this->postRequest(['comment' => ''])->setQuery([
            'docid' => (string)self::DOCID,
            'pcid' => (string)self::PCID,
        ]);
        $result = $this->dispatch(PaperController::class, 'saveanswer', $request);

        self::assertSame('/paper/view?id=' . self::DOCID, $result->redirectUrl());
    }

    public function testSavetmpversionRejectedAttachmentRedirectUsesLoadedPaperDocId(): void
    {
        $this->givenRevisionPaper();
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_AUTHOR], self::OWNER_UID);

        $request = $this->postRequest([
            'comment' => 'updated',
            'attachments' => [''],
        ])->setQuery([
            'docid' => (string)self::DOCID,
            'pcid' => (string)self::PCID,
        ]);
        $result = $this->dispatch(PaperController::class, 'savetmpversion', $request);

        self::assertSame('/paper/view?id=' . self::DOCID, $result->redirectUrl());
    }

    // ==================================================================
    // Fixtures
    // ==================================================================

    /**
     * @param array<string, mixed> $post
     */
    private function ajaxPost(array $post): \Zend_Controller_Request_HttpTestCase
    {
        $request = $this->postRequest($post);
        $request->setHeader('X-Requested-With', 'XMLHttpRequest');

        return $request;
    }

    private function attachmentPost(int $docid, int $uid, string $cid, string $file): \Zend_Controller_Request_HttpTestCase
    {
        return $this->postRequest([], true, [
            'docid' => (string)$docid,
            'uid' => (string)$uid,
            'cid' => $cid,
            'file' => $file,
        ]);
    }

    private function givenLookupPaper(
        ?int $rvid = null,
        bool $paperPresent = true,
    ): void {
        $rvid ??= RVID;
        $baseRow = [
            'DOCID' => self::DOCID,
            'PAPERID' => self::DOCID,
            'RVID' => $rvid,
            'VID' => 0,
            'SID' => 0,
            'UID' => self::OWNER_UID,
            'STATUS' => Episciences_Paper::STATUS_SUBMITTED,
            'VERSION' => 1,
            'IDENTIFIER' => '42',
            'REPOID' => 1,
            'DOI' => '',
            'FLAG' => 'submitted',
            'WHEN' => '2026-01-01 00:00:00',
            'SUBMISSION_DATE' => '2026-01-01 00:00:00',
            'MODIFICATION_DATE' => '2026-01-01 00:00:00',
            'PUBLICATION_DATE' => null,
            'RECORD' => '<record></record>',
        ];
        $latestRow = array_merge($baseRow, [
            'DOCID' => self::LATEST_DOCID,
            'VERSION' => 2,
            'WHEN' => '2026-01-02 00:00:00',
        ]);

        $this->db->respondTo('/FROM `PAPERS`/', function (string $sql) use ($paperPresent, $baseRow, $latestRow): array {
            if (!$paperPresent) {
                return [];
            }
            if (str_contains($sql, 'ORDER BY')) {
                return [$latestRow];
            }

            return [$baseRow];
        });

        $this->installAssignmentAndConflictResponders();
    }

    private function givenAttachmentPaper(
        ?int $rvid = null,
        int $status = Episciences_Paper::STATUS_OK_FOR_REVIEWING,
        int $ownerUid = self::OWNER_UID,
    ): void {
        $rvid ??= RVID;
        $this->db->respondTo('/FROM `PAPERS`/', [[
            'DOCID' => self::DOCID,
            'PAPERID' => self::DOCID,
            'RVID' => $rvid,
            'VID' => 0,
            'SID' => 0,
            'UID' => $ownerUid,
            'STATUS' => $status,
            'VERSION' => 1,
            'IDENTIFIER' => '42',
            'REPOID' => 1,
            'DOI' => '',
            'FLAG' => 'submitted',
            'WHEN' => '2026-01-01 00:00:00',
            'SUBMISSION_DATE' => '2026-01-01 00:00:00',
            'MODIFICATION_DATE' => '2026-01-01 00:00:00',
            'PUBLICATION_DATE' => null,
        ]]);

        $this->installAssignmentAndConflictResponders();
    }

    private function givenRevisionPaper(): void
    {
        $this->givenJournal([Episciences_Review::SETTING_REPOSITORIES => '[1]']);
        Zend_Registry::set('reviewSettings', [Episciences_Review::SETTING_REPOSITORIES => [1]]);

        $this->db->respondTo('/FROM `' . preg_quote(T_PAPER_COMMENTS, '/') . '`/', [[
            'PCID' => self::PCID,
            'PARENTID' => null,
            'TYPE' => Episciences_CommentsManager::TYPE_REVISION_REQUEST,
            'DOCID' => self::DOCID,
            'UID' => 2222,
            'SCREEN_NAME' => 'Requester',
            'MESSAGE' => 'Please revise',
            'FILE' => null,
            'OPTIONS' => null,
            'DEADLINE' => null,
            'WHEN' => '2026-01-01 00:00:00',
        ]]);

        $this->givenAttachmentPaper(status: Episciences_Paper::STATUS_WAITING_FOR_MINOR_REVISION);
    }

    private function installAssignmentAndConflictResponders(): void
    {
        $this->db->respondTo('/FROM `' . preg_quote(T_ASSIGNMENTS, '/') . '`/', function (string $sql): array {
            $rows = [];
            foreach ($this->assignmentsByItem as $itemId => $entries) {
                if (preg_match('/ITEMID = (\d+)/', $sql, $match) === 1 && (int)$match[1] !== $itemId) {
                    continue;
                }
                foreach ($entries as $index => $entry) {
                    if (preg_match("/ROLEID = '([^']+)'/", $sql, $roleMatch) === 1 && $roleMatch[1] !== $entry['role']) {
                        continue;
                    }
                    $rows[] = [
                        'UID' => $entry['uid'],
                        'ID' => $index + 1,
                        'RVID' => RVID,
                        'ITEMID' => $itemId,
                        'ITEM' => 'paper',
                        'TMP_USER' => 0,
                        'ROLEID' => $entry['role'],
                        'STATUS' => $entry['status'],
                        'WHEN' => '2026-01-01 00:00:00',
                        'DEADLINE' => null,
                    ];
                }
            }

            return $rows;
        });

        $this->db->respondTo('/FROM `' . preg_quote(T_USERS, '/') . '`/', static fn(string $sql): array => preg_match('/\bUID = (\d+)/', $sql, $match) === 1 ? [[
            'UID' => (int)$match[1],
            'uuid' => '00000000-0000-4000-8000-' . str_pad($match[1], 12, '0', STR_PAD_LEFT),
            'LANGUEID' => 'en',
            'SCREEN_NAME' => 'User ' . $match[1],
            'EMAIL' => 'user' . $match[1] . '@example.org',
            'FIRSTNAME' => 'Ada',
            'LASTNAME' => 'Lovelace',
        ]] : []);

        $this->db->respondTo('/FROM `' . preg_quote(T_PAPER_CONFLICTS, '/') . '`/', function (): array {
            $rows = [];
            foreach ($this->conflicts as $index => $conflict) {
                $rows[] = [
                    'cid' => $index + 1,
                    'paper_id' => self::DOCID,
                    'by' => $conflict['by'],
                    'answer' => $conflict['answer'],
                    'message' => null,
                    'date' => '2026-01-01 00:00:00',
                    'SCREEN_NAME' => 'Staff',
                ];
            }

            return $rows;
        });
    }

    private static function seedMapperCache(): void
    {
        $accounts = [];
        foreach ([self::UID, self::OWNER_UID, self::COAUTHOR_UID, self::REVIEWER_UID, self::ASSIGNED_EDITOR_UID, self::ASSIGNED_COPY_EDITOR_UID] as $uid) {
            $accounts[$uid] = [
                'UID' => $uid,
                'USERNAME' => 'user_' . $uid,
                'EMAIL' => 'user' . $uid . '@example.org',
                'CIV' => '',
                'FIRSTNAME' => 'Ada',
                'MIDDLENAME' => '',
                'LASTNAME' => 'Lovelace',
                'TIME_REGISTERED' => '2026-01-01 00:00:00',
                'TIME_MODIFIED' => '2026-01-01 00:00:00',
                'VALID' => 1,
            ];
        }
        $property = new ReflectionProperty(\Ccsd_User_Models_UserMapper::class, '_cache');
        $property->setValue(null, $accounts);
    }

    private static function clearMapperCache(): void
    {
        $property = new ReflectionProperty(\Ccsd_User_Models_UserMapper::class, '_cache');
        $property->setValue(null, []);
    }

    private function assertPaperQueriesScopedToCurrentJournal(): void
    {
        $paperQueries = array_filter(
            $this->db->selects(),
            static fn(string $sql): bool => str_contains($sql, 'FROM `PAPERS`')
        );
        self::assertNotEmpty($paperQueries, 'Expected at least one query against PAPERS');
        foreach ($paperQueries as $sql) {
            self::assertMatchesRegularExpression('/`?RVID`?\s*=\s*' . RVID . '\b/', $sql);
        }
    }
}

final class LookupAttachmentTestController extends PaperController
{
    #[\Override]
    protected function findRatingReport(int $docId, int $reviewerUid): ?Episciences_Rating_Report
    {
        return LookupAttachmentTestReport::stored($reviewerUid);
    }
}

final class LookupAttachmentTestReport extends Episciences_Rating_Report
{
    public static int $saved = 0;

    /** @var array<int, self> */
    private static array $stored = [];

    public static function reset(): void
    {
        self::$saved = 0;
        self::$stored = [];
    }

    public static function tempDir(): string
    {
        return dirname(__DIR__, 5) . '/build/test-report-attachments/';
    }

    public static function storeWithFile(int $docId, int $uid, string $criterionId, string $fileName): string
    {
        $dir = self::tempDir();
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        $filePath = $dir . $fileName;
        file_put_contents($filePath, 'test attachment');

        $report = new self();
        $report->setDocid($docId);
        $report->setUid($uid);
        $report->setStatus(Episciences_Rating_Report::STATUS_WIP);
        $report->setCreation_date('2026-01-01 00:00:00');
        $criterion = new Episciences_Rating_Criterion([
            'id' => $criterionId,
            'type' => 'criterion',
            'visibility' => 'editors',
            'comment_setting' => 1,
        ]);
        $criterion->setAttachment($fileName);
        $report->setCriteria([$criterion]);
        self::$stored[$uid] = $report;

        return $filePath;
    }

    public static function createAuxiliaryFile(string $fileName): string
    {
        $dir = self::tempDir();
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        $filePath = $dir . $fileName;
        file_put_contents($filePath, 'auxiliary file');

        return $filePath;
    }

    public static function stored(int $uid): ?self
    {
        return self::$stored[$uid] ?? null;
    }

    public static function cleanTempFiles(): void
    {
        $dir = self::tempDir();
        if (!is_dir($dir)) {
            return;
        }
        $entries = scandir($dir);
        if (is_array($entries)) {
            foreach ($entries as $entry) {
                if ($entry !== '.' && $entry !== '..') {
                    @unlink($dir . $entry);
                }
            }
        }
        @rmdir($dir);
    }

    #[\Override]
    public function getPath(): string
    {
        return self::tempDir();
    }

    #[\Override]
    public function save($path = null, bool $forceDate = false): bool
    {
        self::$saved++;
        return true;
    }
}
