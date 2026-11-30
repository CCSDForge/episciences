<?php

declare(strict_types=1);

namespace unit\modules\journal\controllers;

use Episciences\Crossref\Enqueue\CrossrefDeposit;
use Episciences\Crossref\Enqueue\CrossrefDepositQueuePort;
use Episciences\Crossref\Messenger\Message\UpdateDoiMetadataMessage;
use Episciences\Messenger\Enqueue\BoundedRetryDispatcher;
use Episciences_Acl;
use Episciences_Paper;
use Episciences_Paper_Authors_Repository;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use unit\library\Episciences\Messenger\Enqueue\RestoresStaticQueuePort;
use unit\library\Episciences\Messenger\Enqueue\SpyEnqueueFailureStore;
use unit\library\Episciences\Messenger\Enqueue\SpyMessageBus;
use unit\modules\ControllerTestCase;

require_once __DIR__ . '/../../../library/Episciences/Messenger/Enqueue/SpyMessageBus.php';
require_once __DIR__ . '/../../../library/Episciences/Messenger/Enqueue/SpyEnqueueFailureStore.php';
require_once __DIR__ . '/../../../library/Episciences/Messenger/Enqueue/RestoresStaticQueuePort.php';

/**
 * ORCID of the authors saved from the paper page (postorcidauthor): a Crossref metadata update is
 * queued when the ORCID of a published paper changed.
 *
 * The action runs for real on programmed rows; the Crossref queue is a spy (automatic updates on,
 * every paper eligible).
 */
final class PaperPostOrcidAuthorTest extends ControllerTestCase
{
    use RestoresStaticQueuePort;

    private const int DOCID = 12;
    private const int PAPERID = 10;
    private const string ORCID = '0000-0002-1825-0097';

    private SpyMessageBus $crossrefQueue;

    protected function setUp(): void
    {
        self::loadController('journal', 'PaperController');

        $this->captureStaticQueuePort(CrossrefDeposit::class);
        $this->crossrefQueue = new SpyMessageBus();
        CrossrefDeposit::setPort(new CrossrefDepositQueuePort(
            new BoundedRetryDispatcher($this->crossrefQueue, new SpyEnqueueFailureStore()),
            static fn(int $paperId): bool => true
        ));
        CrossrefDeposit::setEnabled(true);
        Episciences_Paper_Authors_Repository::setCachePool(new ArrayAdapter());

        $this->givenJournal();
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
    }

    protected function tearDown(): void
    {
        $this->restoreStaticQueuePort(CrossrefDeposit::class);
        CrossrefDeposit::setEnabled(null);
        Episciences_Paper_Authors_Repository::setCachePool(new ArrayAdapter());
    }

    private function givenPaper(int $status): void
    {
        $this->db->respondTo('/FROM `PAPERS`/', [[
            'DOCID' => self::DOCID,
            'PAPERID' => self::PAPERID,
            'RVID' => RVID,
            'VID' => 0,
            'SID' => 0,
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
        $this->db->respondTo('/FROM `' . T_PAPER_AUTHORS . '`/', [[
            'idauthors' => 1,
            'paperid' => self::PAPERID,
            'authors' => '{"0":{"fullname":"C. Hooley"}}',
        ]]);
    }

    private function postOrcid(string $orcid): void
    {
        $request = $this->postRequest();
        $request->setHeader('X-Requested-With', 'XMLHttpRequest');
        $request->setRawBody(json_encode(['docid' => self::DOCID, 'authors' => [['C. Hooley', $orcid]]], JSON_THROW_ON_ERROR));

        $this->dispatch(\PaperController::class, 'postorcidauthor', $request);
    }

    /**
     * @return list<int> ids of the papers queued for a Crossref metadata update
     */
    private function crossrefUpdatedPapers(): array
    {
        $messages = array_filter($this->crossrefQueue->dispatched, static fn(object $message): bool => $message instanceof UpdateDoiMetadataMessage);

        return array_values(array_map(static fn(UpdateDoiMetadataMessage $message): int => $message->paperId, $messages));
    }

    public function testOrcidSavedOnAPublishedPaperQueuesACrossrefUpdate(): void
    {
        $this->givenPaper(Episciences_Paper::STATUS_PUBLISHED);

        $this->postOrcid(self::ORCID);

        self::assertStringContainsString(self::ORCID, (string)json_encode($this->db->updates()));
        self::assertSame([self::PAPERID], $this->crossrefUpdatedPapers());
    }

    public function testOrcidSavedOnAnUnpublishedPaperQueuesNothing(): void
    {
        $this->givenPaper(Episciences_Paper::STATUS_BEING_REVIEWED);

        $this->postOrcid(self::ORCID);

        self::assertNotSame([], $this->db->updates());
        self::assertSame([], $this->crossrefUpdatedPapers());
    }

    public function testOrcidUnchangedQueuesNothing(): void
    {
        $this->givenPaper(Episciences_Paper::STATUS_PUBLISHED);
        $this->db->setAffectedRows(0);

        $this->postOrcid('');

        self::assertSame([], $this->crossrefUpdatedPapers());
    }
}
