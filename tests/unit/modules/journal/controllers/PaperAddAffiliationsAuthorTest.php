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
 * Affiliations of an author saved from the paper page (addaffiliationsauthor): a Crossref metadata
 * update is queued when the affiliations of a published paper changed.
 *
 * The action runs for real on programmed rows; the Crossref queue is a spy (automatic updates on,
 * every paper eligible).
 */
final class PaperAddAffiliationsAuthorTest extends ControllerTestCase
{
    use RestoresStaticQueuePort;

    private const int DOCID = 12;
    private const int PAPERID = 10;

    private ?SpyMessageBus $crossrefQueue = null;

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
        $_POST = [];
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

    private function saveAffiliations(bool $withRequestToken = true): void
    {
        $post = [
            'paperidauthors' => (string)self::PAPERID,
            'ideditedaffiauthor' => '0',
            'authorfullname' => 'C. Hooley',
            'authororcid' => '',
            'affiliations' => ['CCSD#https://ror.org/01xyz'],
            'affiliationAcronym' => '',
        ];

        $this->dispatch(\PaperController::class, 'addaffiliationsauthor', $this->postRequest($post, $withRequestToken));
    }

    /**
     * @return list<int> ids of the papers queued for a Crossref metadata update
     */
    private function crossrefUpdatedPapers(): array
    {
        $dispatched = $this->crossrefQueue?->dispatched ?? [];
        $messages = array_filter($dispatched, static fn(object $message): bool => $message instanceof UpdateDoiMetadataMessage);

        return array_values(array_map(static fn(UpdateDoiMetadataMessage $message): int => $message->paperId, $messages));
    }

    public function testAffiliationsSavedOnAPublishedPaperQueueACrossrefUpdate(): void
    {
        $this->givenPaper(Episciences_Paper::STATUS_PUBLISHED);

        $this->saveAffiliations();

        self::assertStringContainsString('01xyz', (string)json_encode($this->db->updates()));
        self::assertSame([self::PAPERID], $this->crossrefUpdatedPapers());
    }

    public function testAffiliationsSavedOnAnUnpublishedPaperQueueNothing(): void
    {
        $this->givenPaper(Episciences_Paper::STATUS_BEING_REVIEWED);

        $this->saveAffiliations();

        self::assertNotSame([], $this->db->updates());
        self::assertSame([], $this->crossrefUpdatedPapers());
    }

    public function testAffiliationsUnchangedQueueNothing(): void
    {
        $this->givenPaper(Episciences_Paper::STATUS_PUBLISHED);
        $this->db->setAffectedRows(0);

        $this->saveAffiliations();

        self::assertSame([], $this->crossrefUpdatedPapers());
    }

    public function testAffiliationsRefusedWithoutRequestTokenQueueNothing(): void
    {
        $this->givenPaper(Episciences_Paper::STATUS_PUBLISHED);

        $this->saveAffiliations(false);

        self::assertSame([], $this->db->updates());
        self::assertSame([], $this->crossrefUpdatedPapers());
    }
}
