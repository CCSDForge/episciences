<?php

declare(strict_types=1);

namespace unit\modules\journal\controllers;

use Episciences\Messenger\Enqueue\BoundedRetryDispatcher;
use Episciences\Next\Enqueue\NextRevalidationQueuePort;
use Episciences\Next\RevalidationService;
use Episciences\Solr\Indexing\Enqueue\SolrIndexing;
use Episciences\Solr\Indexing\Enqueue\SolrIndexQueuePort;
use Episciences\Solr\Indexing\Messenger\Message\IndexPaperMessage;
use Episciences_Acl;
use Episciences_Paper;
use unit\library\Episciences\Messenger\Enqueue\RestoresStaticQueuePort;
use unit\library\Episciences\Messenger\Enqueue\SpyEnqueueFailureStore;
use unit\library\Episciences\Messenger\Enqueue\SpyMessageBus;
use unit\modules\ControllerTestCase;

/**
 * Moving a paper to another section (savesection): a published paper is sent to the search index again.
 *
 * The action runs for real on programmed rows; the Solr and Next.js queues are spies.
 */
final class AdministratepaperSaveSectionIndexingTest extends ControllerTestCase
{
    use RestoresStaticQueuePort;

    private const int DOCID = 12;
    private const int TARGET_SID = 4;

    private SpyMessageBus $solrQueue;

    private mixed $previousRevalidationPort = null;

    #[\Override]
    protected function setUp(): void
    {
        self::loadController('journal', 'AdministratepaperController');

        $this->captureStaticQueuePort(SolrIndexing::class);
        $this->previousRevalidationPort = self::readStaticQueuePort(RevalidationService::class);
        $this->solrQueue = new SpyMessageBus();
        SolrIndexing::setPort(new SolrIndexQueuePort(new BoundedRetryDispatcher($this->solrQueue, new SpyEnqueueFailureStore())));
        RevalidationService::setPort(new NextRevalidationQueuePort(new BoundedRetryDispatcher(new SpyMessageBus(), new SpyEnqueueFailureStore())));

        $this->givenJournal();
        $this->db->respondTo('/FROM `' . T_SECTIONS . '`/', [['SID' => self::TARGET_SID]]);
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->restoreStaticQueuePort(SolrIndexing::class);
        self::writeStaticQueuePort(RevalidationService::class, $this->previousRevalidationPort);
    }

    private function givenPaper(int $status): void
    {
        $this->db->respondTo('/FROM `PAPERS`/', [[
            'DOCID' => self::DOCID,
            'PAPERID' => self::DOCID,
            'RVID' => RVID,
            'VID' => 0,
            'SID' => 2,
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

    private function moveToTheTargetSection(): void
    {
        $this->dispatch(
            \AdministratepaperController::class,
            'savesection',
            $this->postRequest(['docid' => (string)self::DOCID, 'sid' => (string)self::TARGET_SID], true)
        );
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
     * @return list<mixed> sections written to the papers table
     */
    private function writtenSections(): array
    {
        $updates = array_filter($this->db->updates(), static fn(array $update): bool => $update['table'] === T_PAPERS);

        return array_values(array_map(static fn(array $update): mixed => $update['values']['SID'] ?? null, $updates));
    }

    public function testPublishedPaperMovedToAnotherSectionIsReindexed(): void
    {
        $this->givenPaper(Episciences_Paper::STATUS_PUBLISHED);

        $this->moveToTheTargetSection();

        self::assertContains(self::TARGET_SID, $this->writtenSections());
        self::assertSame([self::DOCID], $this->reindexedPapers());
    }

    public function testUnpublishedPaperMovedToAnotherSectionIsNotReindexed(): void
    {
        $this->givenPaper(Episciences_Paper::STATUS_BEING_REVIEWED);

        $this->moveToTheTargetSection();

        self::assertContains(self::TARGET_SID, $this->writtenSections());
        self::assertSame([], $this->reindexedPapers());
    }
}
