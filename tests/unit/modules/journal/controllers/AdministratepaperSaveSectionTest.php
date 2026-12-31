<?php

declare(strict_types=1);

namespace unit\modules\journal\controllers;

use Episciences\Crossref\Enqueue\CrossrefDeposit;
use Episciences\Crossref\Enqueue\CrossrefDepositQueuePort;
use Episciences\Crossref\Messenger\Message\UpdateDoiMetadataMessage;
use Episciences\Messenger\Enqueue\BoundedRetryDispatcher;
use Episciences\Next\Enqueue\NextRevalidationQueuePort;
use Episciences\Next\RevalidationService;
use Episciences\Paper\ManagementRefusal;
use Episciences\Security\AccessLog;
use Episciences\Solr\Indexing\Enqueue\SolrIndexing;
use Episciences\Solr\Indexing\Enqueue\SolrIndexQueuePort;
use Episciences_Acl;
use Episciences_Paper;
use Episciences_Paper_Conflict;
use Episciences_Review;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\MockObject\MockObject;
use ReflectionMethod;
use unit\library\Episciences\Messenger\Enqueue\RestoresStaticQueuePort;
use unit\library\Episciences\Messenger\Enqueue\SpyEnqueueFailureStore;
use unit\library\Episciences\Messenger\Enqueue\SpyMessageBus;
use unit\library\Episciences\Security\SecurityLogCaptureTrait;
use unit\modules\ControllerTestCase;
use unit\modules\support\DispatchResult;
use Zend_Controller_Response_HttpTestCase;

require_once dirname(__DIR__, 3) . '/library/Episciences/Security/SecurityLogCaptureTrait.php';

/**
 * Moving a paper to another section (savesection): request token, paper of the current journal,
 * and the same permissions as the paper management page.
 *
 * The logged user is a real identity with roles; papers and journal are stubbed. The Solr,
 * Next.js and Crossref queues are spies (automatic Crossref updates on, every paper eligible).
 */
final class AdministratepaperSaveSectionTest extends ControllerTestCase
{
    use RestoresStaticQueuePort;
    use SecurityLogCaptureTrait;

    private const int DOCID = 12;
    private const int CURRENT_SID = 2;
    private const int TARGET_SID = 4;

    private mixed $previousRevalidationPort = null;

    private ?SpyMessageBus $revalidationQueue = null;

    private SpyMessageBus $crossrefQueue;

    protected function setUp(): void
    {
        self::loadController('journal', 'AdministratepaperController');

        $this->captureStaticQueuePort(SolrIndexing::class);
        $this->previousRevalidationPort = self::readStaticQueuePort(RevalidationService::class);
        SolrIndexing::setPort(new SolrIndexQueuePort(new BoundedRetryDispatcher(new SpyMessageBus(), new SpyEnqueueFailureStore())));
        $this->revalidationQueue = new SpyMessageBus();
        RevalidationService::setPort(new NextRevalidationQueuePort(new BoundedRetryDispatcher($this->revalidationQueue, new SpyEnqueueFailureStore())));
        $this->captureStaticQueuePort(CrossrefDeposit::class);
        $this->crossrefQueue = new SpyMessageBus();
        CrossrefDeposit::setPort(new CrossrefDepositQueuePort(
            new BoundedRetryDispatcher($this->crossrefQueue, new SpyEnqueueFailureStore()),
            static fn(int $paperId): bool => true
        ));
        CrossrefDeposit::setEnabled(true);
    }

    protected function tearDown(): void
    {
        $this->restoreStaticQueuePort(SolrIndexing::class);
        $this->restoreStaticQueuePort(CrossrefDeposit::class);
        CrossrefDeposit::setEnabled(null);
        self::writeStaticQueuePort(RevalidationService::class, $this->previousRevalidationPort);
    }

    private function givenPaperInASection(int $rvid = RVID, int $status = Episciences_Paper::STATUS_BEING_REVIEWED, int $sid = self::CURRENT_SID): void
    {
        $this->givenJournal();
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $this->db->respondTo('/FROM `PAPERS`/', [[
            'DOCID' => self::DOCID,
            'PAPERID' => self::DOCID,
            'RVID' => $rvid,
            'VID' => 0,
            'SID' => $sid,
            'UID' => 99,
            'STATUS' => $status,
            'VERSION' => 1,
            'IDENTIFIER' => '1234',
            'REPOID' => 1,
            'FLAG' => 'submitted',
            'WHEN' => '2026-01-01 00:00:00',
            'SUBMISSION_DATE' => '2026-01-01 00:00:00',
            'MODIFICATION_DATE' => '2026-01-01 00:00:00',
            'PUBLICATION_DATE' => '2026-01-02 00:00:00',
        ]]);
    }

    private function givenTargetSectionInTheJournal(): void
    {
        $this->db->respondTo('/FROM `' . T_SECTIONS . '`/', [['SID' => self::TARGET_SID]]);
    }

    /**
     * @param array<string, mixed> $post
     */
    private function saveSection(array $post): DispatchResult
    {
        return $this->dispatch(\AdministratepaperController::class, 'savesection', $this->xhrPostRequest($post, true));
    }

    /**
     * @return list<mixed> sections written to the papers table
     */
    private function writtenSections(): array
    {
        $updates = array_filter($this->db->updates(), static fn(array $update): bool => $update['table'] === T_PAPERS);

        return array_values(array_map(static fn(array $update): mixed => $update['values']['SID'] ?? null, $updates));
    }

    /**
     * @return list<int> ids of the papers queued for a Crossref metadata update
     */
    private function crossrefUpdatedPapers(): array
    {
        $messages = array_filter($this->crossrefQueue->dispatched, static fn(object $message): bool => $message instanceof UpdateDoiMetadataMessage);

        return array_values(array_map(static fn(UpdateDoiMetadataMessage $message): int => $message->paperId, $messages));
    }

    private function assertNothingWritten(DispatchResult $result, int $status): void
    {
        self::assertSame('', $result->output);
        self::assertSame($status, $result->statusCode());
        self::assertNull($result->redirectUrl());
        self::assertSame([], $this->revalidationQueue?->dispatched);
        self::assertSame([], $this->crossrefUpdatedPapers());
        self::assertSame([], $this->db->inserts());
        self::assertSame([], $this->db->updates());
        self::assertSame([], $this->db->deletes());
    }

    /**
     * @param array<string, mixed> $settings
     * @return MockObject&Episciences_Review
     */
    private function journal(array $settings = []): Episciences_Review
    {
        $review = $this->createMock(Episciences_Review::class);
        $review->method('getSetting')->willReturnCallback(static fn(string $name) => $settings[$name] ?? null);

        return $review;
    }

    /**
     * @param array<string, mixed> $state
     * @return MockObject&Episciences_Paper
     */
    private function paper(array $state = []): Episciences_Paper
    {
        $paper = $this->createMock(Episciences_Paper::class);
        $paper->method('getRvid')->willReturn($state['rvid'] ?? RVID);
        $paper->method('isDeleted')->willReturn($state['deleted'] ?? false);
        $paper->method('isRemoved')->willReturn($state['removed'] ?? false);
        $paper->method('isOwner')->willReturn($state['owner'] ?? false);
        $paper->method('isCoauthor')->willReturn($state['coAuthor'] ?? false);
        $paper->method('isCoAuthorOfAnyVersion')->willReturn($state['coAuthor'] ?? false);
        $paper->method('isOwnerOrCoAuthor')->willReturn(($state['owner'] ?? false) || ($state['coAuthor'] ?? false));
        $paper->method('isOwnerOrCoAuthorOfAnyVersion')->willReturn(($state['owner'] ?? false) || ($state['coAuthor'] ?? false));
        $paper->method('isAssignedEditorOrCopyEditor')->willReturn($state['assigned'] ?? false);
        $paper->method('checkConflictResponse')->willReturn($state['conflict'] ?? Episciences_Paper_Conflict::AVAILABLE_ANSWER['no']);

        return $paper;
    }

    private function controller(): \AdministratepaperController
    {
        return new \AdministratepaperController($this->getRequest(), new Zend_Controller_Response_HttpTestCase());
    }

    /**
     * @param array<string, mixed> $settings
     */
    private function refusal(Episciences_Paper $paper, array $settings = []): ?ManagementRefusal
    {
        $method = new ReflectionMethod(\AdministratepaperController::class, 'findManagementRefusal');

        /** @var ManagementRefusal|null */
        return $method->invoke($this->controller(), $this->journal($settings), $paper);
    }

    // ------------------------------------------------------------------
    // Request
    // ------------------------------------------------------------------

    /**
     * @return array<string, array{string}>
     */
    public static function rejectedRequestProvider(): array
    {
        return [
            'GET request' => ['GET'],
            'POST request without token' => ['POST'],
        ];
    }

    /**
     * Without the request token nothing is looked up nor written.
     */
    #[DataProvider('rejectedRequestProvider')]
    public function testRequestWithoutTokenIsRefusedBeforeLoadingThePaper(string $method): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $request = $this->postRequest(['docid' => '12', 'sid' => '4']);
        $request->setMethod($method);

        $result = $this->dispatch(\AdministratepaperController::class, 'savesection', $request);

        self::assertSame('', $result->output);
        self::assertSame(403, $result->statusCode());
        self::assertSame([], $this->db->queries());
        self::assertSame([], $this->db->transactions());
        self::assertSame([], $this->db->inserts());
        self::assertSame([], $this->db->updates());
    }

    // ------------------------------------------------------------------
    // Paper permissions
    // ------------------------------------------------------------------

    /**
     * @return array<string, array{array<string, mixed>, ManagementRefusal}>
     */
    public static function unmanageablePaperProvider(): array
    {
        return [
            'paper of another journal' => [['rvid' => RVID + 1], ManagementRefusal::OTHER_JOURNAL],
            'paper deleted by its author' => [['deleted' => true], ManagementRefusal::DELETED_OR_REMOVED],
            'paper removed by the journal' => [['removed' => true], ManagementRefusal::DELETED_OR_REMOVED],
            'own submission' => [['owner' => true], ManagementRefusal::OWN_SUBMISSION_OR_CONFLICT],
            'co-authored paper' => [['coAuthor' => true], ManagementRefusal::OWN_SUBMISSION_OR_CONFLICT],
            'conflict of interest declared' => [
                ['conflict' => Episciences_Paper_Conflict::AVAILABLE_ANSWER['yes']],
                ManagementRefusal::OWN_SUBMISSION_OR_CONFLICT,
            ],
        ];
    }

    /**
     * Refused even to a secretary, as on the paper management page.
     *
     * @param array<string, mixed> $state
     */
    #[DataProvider('unmanageablePaperProvider')]
    public function testPaperThatCannotBeManagedIsRefused(array $state, ManagementRefusal $expected): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);

        self::assertSame($expected, $this->refusal($this->paper($state), [Episciences_Review::SETTING_SYSTEM_IS_COI_ENABLED => '1']));
    }

    public function testSecretaryCanManageAPaperOfTheJournal(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);

        self::assertNull($this->refusal($this->paper()));
    }

    public function testAssignedEditorCanManageThePaper(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_EDITOR]);

        self::assertNull($this->refusal($this->paper(['assigned' => true]), ['encapsulateEditors' => '1']));
    }

    public function testUnassignedEditorIsRefusedWhenEditorsOnlyManageTheirPapers(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_EDITOR]);

        self::assertSame(ManagementRefusal::PERMISSIONS, $this->refusal($this->paper(), ['encapsulateEditors' => '1']));
    }

    public function testUnassignedGuestEditorIsRefused(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_GUEST_EDITOR]);

        self::assertSame(ManagementRefusal::PERMISSIONS, $this->refusal($this->paper()));
    }

    // ------------------------------------------------------------------
    // Crossref metadata update
    // ------------------------------------------------------------------

    public function testPublishedPaperMovedToAnotherSectionQueuesACrossrefUpdate(): void
    {
        $this->givenPaperInASection(RVID, Episciences_Paper::STATUS_PUBLISHED);
        $this->givenTargetSectionInTheJournal();

        self::assertSame('true', $this->saveSection(['docid' => (string)self::DOCID, 'sid' => (string)self::TARGET_SID])->output);

        // the section is sent to Crossref as the issue
        self::assertSame([self::DOCID], $this->crossrefUpdatedPapers());
    }

    public function testUnpublishedPaperMovedToAnotherSectionQueuesNothing(): void
    {
        $this->givenPaperInASection(RVID, Episciences_Paper::STATUS_BEING_REVIEWED);
        $this->givenTargetSectionInTheJournal();

        self::assertSame('true', $this->saveSection(['docid' => (string)self::DOCID, 'sid' => (string)self::TARGET_SID])->output);

        self::assertSame([], $this->crossrefUpdatedPapers());
    }

    public function testPostingTheCurrentSectionQueuesNothing(): void
    {
        $this->givenPaperInASection(RVID, Episciences_Paper::STATUS_PUBLISHED, self::TARGET_SID);
        $this->givenTargetSectionInTheJournal();

        self::assertSame('true', $this->saveSection(['docid' => (string)self::DOCID, 'sid' => (string)self::TARGET_SID])->output);

        self::assertSame([], $this->crossrefUpdatedPapers());
    }

    // ------------------------------------------------------------------
    // Section
    // ------------------------------------------------------------------

    public function testPaperIsMovedToASectionOfTheJournal(): void
    {
        $this->givenPaperInASection();
        $this->givenTargetSectionInTheJournal();

        $result = $this->saveSection(['docid' => (string)self::DOCID, 'sid' => (string)self::TARGET_SID]);

        self::assertSame('true', $result->output);
        self::assertContains(self::TARGET_SID, $this->writtenSections());
        self::assertSame([], $this->loggedEvents());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function noSectionValues(): iterable
    {
        yield 'empty choice' => [''];
        yield 'zero' => ['0'];
    }

    #[DataProvider('noSectionValues')]
    public function testPaperCanBeTakenOutOfItsSection(string $noSection): void
    {
        $this->givenPaperInASection();

        $result = $this->saveSection(['docid' => (string)self::DOCID, 'sid' => $noSection]);

        self::assertSame('true', $result->output);
        self::assertSame(200, $result->statusCode());
        self::assertNotSame([], $this->writtenSections());
        self::assertSame([0], array_values(array_unique(array_map('intval', $this->writtenSections()))));
    }

    public function testSectionOfAnotherJournalIsAnsweredAsUnknown(): void
    {
        $this->givenPaperInASection();

        $result = $this->saveSection(['docid' => (string)self::DOCID, 'sid' => (string)self::TARGET_SID]);

        $this->assertNothingWritten($result, 404);
        self::assertSame([[AccessLog::NOT_FOUND_MASKED, 'section_not_in_journal']], $this->loggedEvents());
        self::assertSame(['begin', 'rollback'], $this->db->transactions());
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function papersThatAreNotIds(): iterable
    {
        yield 'list of ids' => [[(string)self::DOCID]];
        yield 'negative' => ['-12'];
    }

    #[DataProvider('papersThatAreNotIds')]
    public function testPaperThatIsNotAnIdIsAnsweredAsUnknown(mixed $docId): void
    {
        $this->givenPaperInASection();
        $this->givenTargetSectionInTheJournal();

        $result = $this->saveSection(['docid' => $docId, 'sid' => (string)self::TARGET_SID]);

        $this->assertNothingWritten($result, 404);
        self::assertSame([[AccessLog::NOT_FOUND_MASKED, 'paper_not_in_journal']], $this->loggedEvents());
        self::assertSame([], $this->db->transactions());
    }

    public function testPaperOfAnotherJournalIsAnsweredAsUnknown(): void
    {
        $this->givenPaperInASection(RVID + 1);
        $this->givenTargetSectionInTheJournal();

        $result = $this->saveSection(['docid' => (string)self::DOCID, 'sid' => (string)self::TARGET_SID]);

        $this->assertNothingWritten($result, 404);
        self::assertNotSame([], array_filter(
            $this->db->selects(),
            static fn(string $sql): bool => preg_match('/FROM `PAPERS`.*\(RVID = ' . RVID . '\)/s', $sql) === 1
        ), 'the paper is looked for in the current journal only');
        self::assertSame([[AccessLog::NOT_FOUND_MASKED, 'other_journal']], $this->loggedEvents());
        self::assertSame([], $this->db->transactions());
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function sectionsThatAreNotIds(): iterable
    {
        yield 'negative' => ['-1'];
        yield 'text' => ['four'];
        yield 'list of ids' => [[(string)self::TARGET_SID]];
        yield 'missing' => [null];
    }

    #[DataProvider('sectionsThatAreNotIds')]
    public function testSectionMustBeAnExistingSectionNumberOrNone(mixed $sid): void
    {
        $this->givenPaperInASection();
        $this->givenTargetSectionInTheJournal();
        $post = ['docid' => (string)self::DOCID];
        if ($sid !== null) {
            $post['sid'] = $sid;
        }

        $result = $this->saveSection($post);

        $this->assertNothingWritten($result, 400);
        self::assertSame([], $this->db->transactions());
    }

    public function testUnknownPaperIsAnsweredAsUnknown(): void
    {
        $this->givenJournal();
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $this->givenTargetSectionInTheJournal();

        $result = $this->saveSection(['docid' => (string)self::DOCID, 'sid' => (string)self::TARGET_SID]);

        $this->assertNothingWritten($result, 404);
        self::assertSame([[AccessLog::NOT_FOUND_MASKED, 'paper_not_in_journal']], $this->loggedEvents());
    }

    public function testUnassignedGuestEditorKeepsTheSection(): void
    {
        $this->givenPaperInASection();
        $this->givenTargetSectionInTheJournal();
        $this->logInAs([Episciences_Acl::ROLE_GUEST_EDITOR]);

        $result = $this->saveSection(['docid' => (string)self::DOCID, 'sid' => (string)self::TARGET_SID]);

        $this->assertNothingWritten($result, 403);
        self::assertSame([[AccessLog::HTTP_FORBIDDEN, 'paper_permissions']], $this->loggedEvents());
    }

    /**
     * The website cache is invalidated only when the Next.js front is on: the switch is a constant,
     * hence a process of its own.
     */
    #[RunInSeparateProcess]
    public function testWebsiteCacheFollowsTheNewSection(): void
    {
        define('EPISCIENCES_ENABLE_NEXT_FRONT', true);
        $this->givenPaperInASection();
        $this->givenTargetSectionInTheJournal();

        self::assertSame('true', $this->saveSection(['docid' => (string)self::DOCID, 'sid' => (string)self::TARGET_SID])->output);

        self::assertNotSame([], $this->revalidationQueue?->dispatched);
    }

    #[RunInSeparateProcess]
    public function testWebsiteCacheIsKeptForASectionOfAnotherJournal(): void
    {
        define('EPISCIENCES_ENABLE_NEXT_FRONT', true);
        $this->givenPaperInASection();

        $result = $this->saveSection(['docid' => (string)self::DOCID, 'sid' => (string)self::TARGET_SID]);

        $this->assertNothingWritten($result, 404);
    }
}
