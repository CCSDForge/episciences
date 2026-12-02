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
use Episciences\Solr\Indexing\Enqueue\SolrIndexing;
use Episciences\Solr\Indexing\Enqueue\SolrIndexQueuePort;
use Episciences_Acl;
use Episciences_Paper;
use Episciences_Paper_Conflict;
use Episciences_Review;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use ReflectionMethod;
use unit\library\Episciences\Messenger\Enqueue\RestoresStaticQueuePort;
use unit\library\Episciences\Messenger\Enqueue\SpyEnqueueFailureStore;
use unit\library\Episciences\Messenger\Enqueue\SpyMessageBus;
use unit\modules\ControllerTestCase;
use Zend_Controller_Response_HttpTestCase;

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

    private const int DOCID = 12;
    private const int CURRENT_SID = 2;
    private const int TARGET_SID = 3;

    private SpyMessageBus $crossrefQueue;

    protected function setUp(): void
    {
        self::loadController('journal', 'AdministratepaperController');

        $this->captureStaticQueuePort(SolrIndexing::class);
        $this->captureStaticQueuePort(RevalidationService::class);
        $this->captureStaticQueuePort(CrossrefDeposit::class);
        SolrIndexing::setPort(new SolrIndexQueuePort(new BoundedRetryDispatcher(new SpyMessageBus(), new SpyEnqueueFailureStore())));
        RevalidationService::setPort(new NextRevalidationQueuePort(new BoundedRetryDispatcher(new SpyMessageBus(), new SpyEnqueueFailureStore())));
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
        $this->restoreStaticQueuePort(RevalidationService::class);
        $this->restoreStaticQueuePort(CrossrefDeposit::class);
        CrossrefDeposit::setEnabled(null);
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

    private function givenStoredPaper(int $status, int $sid = self::CURRENT_SID): void
    {
        $this->givenJournal();
        $this->db->respondTo('/FROM `PAPERS`/', [[
            'DOCID' => self::DOCID,
            'PAPERID' => self::DOCID,
            'RVID' => RVID,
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
        // the target section exists in the journal
        $this->db->respondTo('/FOR UPDATE/', [['SID' => self::TARGET_SID]]);
    }

    private function moveToTargetSection(): string
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $request = $this->postRequest(['docid' => (string)self::DOCID, 'sid' => (string)self::TARGET_SID], true);

        return $this->dispatch(\AdministratepaperController::class, 'savesection', $request)->output;
    }

    /**
     * @return list<int> ids of the papers queued for a Crossref metadata update
     */
    private function crossrefUpdatedPapers(): array
    {
        $messages = array_filter($this->crossrefQueue->dispatched, static fn(object $message): bool => $message instanceof UpdateDoiMetadataMessage);

        return array_values(array_map(static fn(UpdateDoiMetadataMessage $message): int => $message->paperId, $messages));
    }

    public function testPublishedPaperMovedToAnotherSectionQueuesACrossrefUpdate(): void
    {
        $this->givenStoredPaper(Episciences_Paper::STATUS_PUBLISHED);

        self::assertSame('true', $this->moveToTargetSection());

        // the section is sent to Crossref as the issue
        self::assertSame([self::DOCID], $this->crossrefUpdatedPapers());
    }

    public function testUnpublishedPaperMovedToAnotherSectionQueuesNothing(): void
    {
        $this->givenStoredPaper(Episciences_Paper::STATUS_BEING_REVIEWED);

        self::assertSame('true', $this->moveToTargetSection());

        self::assertSame([], $this->crossrefUpdatedPapers());
    }

    public function testPostingTheCurrentSectionQueuesNothing(): void
    {
        $this->givenStoredPaper(Episciences_Paper::STATUS_PUBLISHED, self::TARGET_SID);

        self::assertSame('true', $this->moveToTargetSection());

        self::assertSame([], $this->crossrefUpdatedPapers());
    }
}
