<?php

declare(strict_types=1);

namespace unit\modules\journal\controllers;

use Episciences\Crossref\Enqueue\CrossrefDeposit;
use Episciences\Crossref\Enqueue\CrossrefDepositQueuePort;
use Episciences\Crossref\Messenger\Message\UpdateDoiMetadataMessage;
use Episciences\Messenger\Enqueue\BoundedRetryDispatcher;
use Episciences\Next\Enqueue\NextRevalidationQueuePort;
use Episciences\Next\RevalidationService;
use Episciences\Security\AccessLog;
use Episciences\Solr\Indexing\Enqueue\SolrIndexing;
use Episciences\Solr\Indexing\Enqueue\SolrIndexQueuePort;
use Episciences\Solr\Indexing\Messenger\Message\IndexPaperMessage;
use Episciences_Acl;
use Episciences_Paper;
use Episciences_Paper_Conflict;
use Episciences_Review;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use unit\library\Episciences\Messenger\Enqueue\RestoresStaticQueuePort;
use unit\library\Episciences\Messenger\Enqueue\SpyEnqueueFailureStore;
use unit\library\Episciences\Messenger\Enqueue\SpyMessageBus;
use unit\library\Episciences\Security\SecurityLogCaptureTrait;
use unit\modules\ControllerTestCase;
use unit\modules\support\DispatchResult;
use Zend_Controller_Request_HttpTestCase;

require_once dirname(__DIR__, 3) . '/library/Episciences/Security/SecurityLogCaptureTrait.php';

/**
 * Moving a paper to another master volume (savemastervolume): request token, paper the user may
 * manage, volume of the current journal.
 *
 * The action runs for real on programmed rows; the Solr, Next.js and Crossref queues are spies
 * (automatic Crossref updates on, every paper eligible).
 */
final class AdministratepaperSaveMasterVolumeTest extends ControllerTestCase
{
    use RestoresStaticQueuePort;
    use SecurityLogCaptureTrait;

    private const DOCID = 12;
    private const CURRENT_VID = 2;
    private const TARGET_VID = 3;

    private SpyMessageBus $solrQueue;

    private SpyMessageBus $crossrefQueue;

    private ?SpyMessageBus $revalidationQueue = null;

    private mixed $previousRevalidationPort;

    private string $conflictAnswer = Episciences_Paper_Conflict::AVAILABLE_ANSWER['no'];

    protected function setUp(): void
    {
        self::loadController('journal', 'AdministratepaperController');

        $this->captureStaticQueuePort(SolrIndexing::class);
        $this->previousRevalidationPort = self::readStaticQueuePort(RevalidationService::class);
        $this->solrQueue = new SpyMessageBus();
        SolrIndexing::setPort(new SolrIndexQueuePort(new BoundedRetryDispatcher($this->solrQueue, new SpyEnqueueFailureStore())));
        $this->revalidationQueue = new SpyMessageBus();
        RevalidationService::setPort(new NextRevalidationQueuePort(new BoundedRetryDispatcher($this->revalidationQueue, new SpyEnqueueFailureStore())));
        $this->captureStaticQueuePort(CrossrefDeposit::class);
        $this->crossrefQueue = new SpyMessageBus();
        CrossrefDeposit::setPort(new CrossrefDepositQueuePort(
            new BoundedRetryDispatcher($this->crossrefQueue, new SpyEnqueueFailureStore()),
            static fn(int $paperId): bool => true
        ));
        CrossrefDeposit::setEnabled(true);

        // the conflict of interest check is on: the logged user answered it ($conflictAnswer)
        $this->givenJournal([Episciences_Review::SETTING_SYSTEM_IS_COI_ENABLED => '1']);
        $this->db->respondTo('/FROM `paper_conflicts`/', fn(): array => [[
            'cid' => 1,
            'paper_id' => self::DOCID,
            'by' => self::UID,
            'answer' => $this->conflictAnswer,
            'date' => '2026-01-01 00:00:00',
            'SCREEN_NAME' => 'user',
        ]]);
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
    }

    protected function tearDown(): void
    {
        $this->restoreStaticQueuePort(SolrIndexing::class);
        $this->restoreStaticQueuePort(CrossrefDeposit::class);
        CrossrefDeposit::setEnabled(null);
        self::writeStaticQueuePort(RevalidationService::class, $this->previousRevalidationPort);
    }

    private function givenPaper(int $status, int $vid = self::CURRENT_VID, int $uid = 99, int $rvid = RVID): void
    {
        $this->db->respondTo('/FROM `PAPERS`/', [[
            'DOCID' => self::DOCID,
            'PAPERID' => self::DOCID,
            'RVID' => $rvid,
            'VID' => $vid,
            'SID' => 0,
            'UID' => $uid,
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

    private function givenTargetVolumeInTheJournal(): void
    {
        $this->db->respondTo('/FROM `VOLUME` WHERE \(VID = ' . self::TARGET_VID . '\)/', [['VID' => self::TARGET_VID, 'RVID' => RVID, 'POSITION' => 1]]);
    }

    private function move(?Zend_Controller_Request_HttpTestCase $request = null): string
    {
        return $this->dispatchMove($request)->output;
    }

    private function dispatchMove(?Zend_Controller_Request_HttpTestCase $request = null): DispatchResult
    {
        $request ??= $this->xhrPostRequest(['docid' => (string)self::DOCID, 'vid' => (string)self::TARGET_VID], true);

        return $this->dispatch(\AdministratepaperController::class, 'savemastervolume', $request);
    }

    private function assertNothingWritten(): void
    {
        self::assertSame([], $this->db->inserts());
        self::assertSame([], $this->db->updates());
        self::assertSame([], $this->db->deletes());
        self::assertSame([], $this->reindexedPapers());
        self::assertSame([], $this->crossrefUpdatedPapers());
        self::assertSame([], $this->revalidationQueue?->dispatched);
    }

    /**
     * @return list<array<string, mixed>> values written to the papers table
     */
    private function paperUpdates(): array
    {
        $updates = array_filter($this->db->updates(), static fn(array $update): bool => $update['table'] === T_PAPERS);

        return array_column($updates, 'values');
    }

    /**
     * @return list<int> ids of the papers sent to the Solr index
     */
    private function reindexedPapers(): array
    {
        $messages = array_filter($this->solrQueue->dispatched, static fn(object $message): bool => $message instanceof IndexPaperMessage);

        return array_values(array_map(static fn(IndexPaperMessage $message): int => $message->docId, $messages));
    }

    /**
     * @return list<int> ids of the papers queued for a Crossref metadata update
     */
    private function crossrefUpdatedPapers(): array
    {
        $messages = array_filter($this->crossrefQueue->dispatched, static fn(object $message): bool => $message instanceof UpdateDoiMetadataMessage);

        return array_values(array_map(static fn(UpdateDoiMetadataMessage $message): int => $message->paperId, $messages));
    }

    public function testPublishedPaperMovedToAnotherVolumeIsSavedAndReindexed(): void
    {
        $this->givenPaper(Episciences_Paper::STATUS_PUBLISHED);
        $this->givenTargetVolumeInTheJournal();

        self::assertSame('1', $this->move());

        self::assertCount(1, $this->paperUpdates());
        self::assertSame(self::TARGET_VID, $this->paperUpdates()[0]['VID']);
        self::assertSame([self::DOCID], $this->reindexedPapers());
        // the volume is part of the Crossref metadata
        self::assertSame([self::DOCID], $this->crossrefUpdatedPapers());
    }

    public function testUnpublishedPaperMovedToAnotherVolumeIsNotReindexed(): void
    {
        $this->givenPaper(Episciences_Paper::STATUS_BEING_REVIEWED);
        $this->givenTargetVolumeInTheJournal();

        self::assertSame('1', $this->move());

        self::assertCount(1, $this->paperUpdates());
        self::assertSame([], $this->reindexedPapers());
        self::assertSame([], $this->crossrefUpdatedPapers());
    }

    public function testPostingTheCurrentVolumeChangesNothing(): void
    {
        $this->givenPaper(Episciences_Paper::STATUS_PUBLISHED, self::TARGET_VID);
        $this->givenTargetVolumeInTheJournal();

        self::assertSame('1', $this->move());

        self::assertSame([], $this->db->inserts());
        self::assertSame([], $this->db->updates());
        self::assertSame([], $this->db->deletes());
        self::assertSame([], $this->reindexedPapers());
        self::assertSame([], $this->crossrefUpdatedPapers());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function noVolumeValues(): iterable
    {
        yield 'empty choice' => [''];
        yield 'zero' => ['0'];
    }

    #[DataProvider('noVolumeValues')]
    public function testPaperCanBeTakenOutOfItsVolume(string $noVolume): void
    {
        $this->givenPaper(Episciences_Paper::STATUS_PUBLISHED);

        $result = $this->dispatchMove($this->xhrPostRequest(['docid' => (string)self::DOCID, 'vid' => $noVolume], true));

        self::assertSame('1', $result->output);
        self::assertSame(200, $result->statusCode());
        self::assertCount(1, $this->paperUpdates());
        self::assertSame(0, (int)$this->paperUpdates()[0]['VID']);
        self::assertSame([self::DOCID], $this->reindexedPapers());
    }

    public function testVolumeOfAnotherJournalIsAnsweredAsUnknown(): void
    {
        $this->givenPaper(Episciences_Paper::STATUS_PUBLISHED);

        $result = $this->dispatchMove();

        self::assertSame('', $result->output);
        self::assertSame(404, $result->statusCode());
        self::assertNull($result->redirectUrl());
        self::assertMatchesRegularExpression('/FROM `VOLUME` WHERE \(VID = ' . self::TARGET_VID . '\) AND \(RVID = ' . RVID . '\)/', implode("\n", $this->db->selects()));
        self::assertSame([[AccessLog::NOT_FOUND_MASKED, 'volume_not_in_journal']], $this->loggedEvents());
        $this->assertNothingWritten();
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function volumesThatAreNotIds(): iterable
    {
        yield 'negative' => ['-1'];
        yield 'text' => ['three'];
        yield 'decimal' => ['3.5'];
        yield 'list of ids' => [[(string)self::TARGET_VID]];
    }

    #[DataProvider('volumesThatAreNotIds')]
    public function testVolumeMustBeAnExistingVolumeNumberOrNone(mixed $vid): void
    {
        $this->givenPaper(Episciences_Paper::STATUS_PUBLISHED);
        $this->givenTargetVolumeInTheJournal();

        $result = $this->dispatchMove($this->xhrPostRequest(['docid' => (string)self::DOCID, 'vid' => $vid], true));

        self::assertSame('', $result->output);
        self::assertSame(400, $result->statusCode());
        $this->assertNothingWritten();
    }

    public function testVolumeIsRequired(): void
    {
        $this->givenPaper(Episciences_Paper::STATUS_PUBLISHED);

        $result = $this->dispatchMove($this->xhrPostRequest(['docid' => (string)self::DOCID], true));

        self::assertSame(400, $result->statusCode());
        $this->assertNothingWritten();
    }

    public function testGetRequestChangesNothing(): void
    {
        $this->givenPaper(Episciences_Paper::STATUS_PUBLISHED);
        $this->givenTargetVolumeInTheJournal();

        $this->move($this->getRequest(['docid' => (string)self::DOCID, 'vid' => (string)self::TARGET_VID]));

        self::assertSame([], $this->db->inserts());
        self::assertSame([], $this->db->updates());
        self::assertSame([], $this->db->deletes());
        self::assertSame([], $this->reindexedPapers());
    }

    public function testPostWithoutTokenIsRefusedBeforeLoadingThePaper(): void
    {
        $this->givenPaper(Episciences_Paper::STATUS_PUBLISHED);
        $this->givenTargetVolumeInTheJournal();

        $result = $this->dispatchMove($this->postRequest(['docid' => (string)self::DOCID, 'vid' => (string)self::TARGET_VID]));

        self::assertSame('', $result->output);
        self::assertSame(403, $result->statusCode());
        self::assertSame([], $this->db->queries());
        $this->assertNothingWritten();
    }

    public function testUnknownPaperIsAnsweredAsUnknown(): void
    {
        $this->givenTargetVolumeInTheJournal();

        $result = $this->dispatchMove();

        self::assertSame('', $result->output);
        self::assertSame(404, $result->statusCode());
        self::assertNull($result->redirectUrl());
        self::assertSame([[AccessLog::NOT_FOUND_MASKED, 'paper_not_in_journal']], $this->loggedEvents());
        $this->assertNothingWritten();
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function papersThatAreNotIds(): iterable
    {
        yield 'list of ids' => [[(string)self::DOCID]];
        yield 'negative' => ['-12'];
        yield 'text' => ['twelve'];
    }

    #[DataProvider('papersThatAreNotIds')]
    public function testPaperThatIsNotAnIdIsAnsweredAsUnknown(mixed $docId): void
    {
        $this->givenPaper(Episciences_Paper::STATUS_PUBLISHED);
        $this->givenTargetVolumeInTheJournal();

        $result = $this->dispatchMove($this->xhrPostRequest(['docid' => $docId, 'vid' => (string)self::TARGET_VID], true));

        self::assertSame(404, $result->statusCode());
        self::assertSame([[AccessLog::NOT_FOUND_MASKED, 'paper_not_in_journal']], $this->loggedEvents());
        $this->assertNothingWritten();
    }

    public function testPaperOfAnotherJournalIsAnsweredAsUnknown(): void
    {
        $this->givenPaper(Episciences_Paper::STATUS_PUBLISHED, self::CURRENT_VID, 99, RVID + 1);
        $this->givenTargetVolumeInTheJournal();

        $result = $this->dispatchMove();

        self::assertSame(404, $result->statusCode());
        self::assertNull($result->redirectUrl());
        self::assertNotSame([], array_filter(
            $this->db->selects(),
            static fn(string $sql): bool => preg_match('/FROM `PAPERS`.*\(RVID = ' . RVID . '\)/s', $sql) === 1
        ), 'the paper is looked for in the current journal only');
        self::assertSame([[AccessLog::NOT_FOUND_MASKED, 'other_journal']], $this->loggedEvents());
        $this->assertNothingWritten();
    }

    public function testRemovedPaperKeepsItsVolume(): void
    {
        $this->givenPaper(Episciences_Paper::STATUS_REMOVED);
        $this->givenTargetVolumeInTheJournal();

        $result = $this->dispatchMove();

        self::assertSame(403, $result->statusCode());
        self::assertSame([[AccessLog::HTTP_FORBIDDEN, 'deleted_or_removed']], $this->loggedEvents());
        $this->assertNothingWritten();
    }

    public function testUnassignedGuestEditorKeepsTheVolume(): void
    {
        $this->givenPaper(Episciences_Paper::STATUS_PUBLISHED);
        $this->givenTargetVolumeInTheJournal();
        $this->logInAs([Episciences_Acl::ROLE_GUEST_EDITOR]);

        $result = $this->dispatchMove();

        self::assertSame(403, $result->statusCode());
        self::assertSame([[AccessLog::HTTP_FORBIDDEN, 'paper_permissions']], $this->loggedEvents());
        $this->assertNothingWritten();
    }

    public function testOwnSubmissionIsRefused(): void
    {
        $this->givenPaper(Episciences_Paper::STATUS_PUBLISHED, self::CURRENT_VID, self::UID);
        $this->givenTargetVolumeInTheJournal();

        $result = $this->dispatchMove();

        self::assertSame('', $result->output);
        self::assertSame(403, $result->statusCode());
        $this->assertNothingWritten();
    }

    public function testPaperWithADeclaredConflictIsRefused(): void
    {
        $this->givenPaper(Episciences_Paper::STATUS_PUBLISHED);
        $this->givenTargetVolumeInTheJournal();
        $this->conflictAnswer = Episciences_Paper_Conflict::AVAILABLE_ANSWER['yes'];

        $result = $this->dispatchMove();

        self::assertSame('', $result->output);
        self::assertSame(403, $result->statusCode());
        $this->assertNothingWritten();
    }

    /**
     * The website cache is invalidated only when the Next.js front is on: the switch is a constant,
     * hence a process of its own.
     */
    #[RunInSeparateProcess]
    public function testWebsiteCacheFollowsTheNewVolume(): void
    {
        define('EPISCIENCES_ENABLE_NEXT_FRONT', true);
        $this->givenPaper(Episciences_Paper::STATUS_PUBLISHED);
        $this->givenTargetVolumeInTheJournal();

        self::assertSame('1', $this->move());

        self::assertNotSame([], $this->revalidationQueue?->dispatched);
    }

    #[RunInSeparateProcess]
    public function testWebsiteCacheIsKeptForAVolumeOfAnotherJournal(): void
    {
        define('EPISCIENCES_ENABLE_NEXT_FRONT', true);
        $this->givenPaper(Episciences_Paper::STATUS_PUBLISHED);

        self::assertSame(404, $this->dispatchMove()->statusCode());

        $this->assertNothingWritten();
    }
}
