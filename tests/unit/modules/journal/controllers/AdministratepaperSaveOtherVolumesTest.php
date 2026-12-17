<?php

declare(strict_types=1);

namespace unit\modules\journal\controllers;

use Episciences\Messenger\Enqueue\BoundedRetryDispatcher;
use Episciences\Next\Enqueue\NextRevalidationQueuePort;
use Episciences\Next\RevalidationService;
use Episciences\Security\AccessLog;
use Episciences\Solr\Indexing\Enqueue\SolrIndexing;
use Episciences\Solr\Indexing\Enqueue\SolrIndexQueuePort;
use Episciences_Acl;
use Episciences_Paper;
use Episciences_Paper_Conflict;
use Episciences_Review;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use unit\library\Episciences\Messenger\Enqueue\RestoresStaticQueuePort;
use unit\library\Episciences\Messenger\Enqueue\SpyEnqueueFailureStore;
use unit\library\Episciences\Messenger\Enqueue\SpyMessageBus;
use unit\library\Episciences\Security\SecurityLogCaptureTrait;
use unit\modules\ControllerTestCase;
use unit\modules\support\DispatchResult;
use Zend_Controller_Request_HttpTestCase;
use Zend_Registry;

require_once dirname(__DIR__, 3) . '/library/Episciences/Security/SecurityLogCaptureTrait.php';

/**
 * Setting the secondary volumes of a paper (saveothervolumes): request token, paper the user may
 * manage, volumes of the current journal.
 *
 * The action runs for real on programmed rows; the Solr and Next.js queues are spies.
 */
final class AdministratepaperSaveOtherVolumesTest extends ControllerTestCase
{
    use RestoresStaticQueuePort;
    use SecurityLogCaptureTrait;

    private const DOCID = 12;
    private const MASTER_VID = 2;
    private const OTHER_VID = 3;

    private string $conflictAnswer = Episciences_Paper_Conflict::AVAILABLE_ANSWER['no'];

    private ?SpyMessageBus $revalidationQueue = null;

    private mixed $previousRevalidationPort = null;

    private mixed $previousAppLogger = null;

    private bool $hadAppLogger = false;

    protected function setUp(): void
    {
        self::loadController('journal', 'AdministratepaperController');

        $this->captureStaticQueuePort(SolrIndexing::class);
        SolrIndexing::setPort(new SolrIndexQueuePort(new BoundedRetryDispatcher(new SpyMessageBus(), new SpyEnqueueFailureStore())));
        $this->previousRevalidationPort = self::readStaticQueuePort(RevalidationService::class);
        $this->revalidationQueue = new SpyMessageBus();
        RevalidationService::setPort(new NextRevalidationQueuePort(new BoundedRetryDispatcher($this->revalidationQueue, new SpyEnqueueFailureStore())));
        $this->hadAppLogger = Zend_Registry::isRegistered('appLogger');
        $this->previousAppLogger = $this->hadAppLogger ? Zend_Registry::get('appLogger') : null;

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
        self::writeStaticQueuePort(RevalidationService::class, $this->previousRevalidationPort);
        if ($this->hadAppLogger) {
            Zend_Registry::set('appLogger', $this->previousAppLogger);
        } else {
            Zend_Registry::getInstance()->offsetUnset('appLogger');
        }
    }

    private function givenPaper(int $uid = 99): void
    {
        $this->db->respondTo('/FROM `PAPERS`/', [self::paperRow($uid)]);
    }

    /**
     * The paper is found once: the stored document is not rebuilt after the volumes are saved
     */
    private function givenPaperFoundOnce(): void
    {
        $loads = 0;
        $this->db->respondTo('/FROM `PAPERS`/', static function () use (&$loads): array {
            return $loads++ === 0 ? [self::paperRow(99)] : [];
        });
    }

    /**
     * @return array<string, mixed>
     */
    private static function paperRow(int $uid): array
    {
        return [
            'DOCID' => self::DOCID,
            'PAPERID' => self::DOCID,
            'RVID' => RVID,
            'VID' => self::MASTER_VID,
            'SID' => 0,
            'UID' => $uid,
            'STATUS' => Episciences_Paper::STATUS_BEING_REVIEWED,
            'VERSION' => 1,
            'IDENTIFIER' => '1234',
            'REPOID' => 1,
            'FLAG' => 'submitted',
            'WHEN' => '2026-01-01 00:00:00',
            'SUBMISSION_DATE' => '2026-01-01 00:00:00',
            'MODIFICATION_DATE' => '2026-01-01 00:00:00',
        ];
    }

    private function givenOtherVolumeInTheJournal(): void
    {
        $this->db->respondTo('/FROM `VOLUME` WHERE \(VID = ' . self::OTHER_VID . '\)/', [['VID' => self::OTHER_VID, 'RVID' => RVID, 'POSITION' => 1]]);
    }

    private function save(?Zend_Controller_Request_HttpTestCase $request = null): DispatchResult
    {
        $request ??= $this->xhrPostRequest(['docid' => (string)self::DOCID, 'vids' => [(string)self::OTHER_VID]], true);

        return $this->dispatch(\AdministratepaperController::class, 'saveothervolumes', $request);
    }

    /**
     * @return list<string> conditions of the deletions from the secondary volumes table
     */
    private function otherVolumeDeletions(): array
    {
        $deletes = array_filter($this->db->deletes(), static fn(array $delete): bool => $delete['table'] === T_VOLUME_PAPER);

        return array_values(array_map(static fn(array $delete): string => (string)$delete['where'], $deletes));
    }

    /**
     * @return list<array<mixed>> values of the secondary volumes added
     */
    private function addedOtherVolumes(): array
    {
        $inserts = array_filter(
            $this->db->queries(),
            static fn(array $query): bool => str_contains($query['sql'], 'INSERT INTO ' . T_VOLUME_PAPER)
        );

        return array_values(array_map(static fn(array $query): array => $query['bind'], $inserts));
    }

    private function assertRefused(DispatchResult $result, int $status = 403): void
    {
        self::assertSame('', $result->output);
        self::assertSame($status, $result->statusCode());
        self::assertNull($result->redirectUrl());
        self::assertSame([], $this->revalidationQueue?->dispatched);
        self::assertSame([], $this->db->inserts());
        self::assertSame([], $this->db->updates());
        self::assertSame([], $this->db->deletes());
    }

    /**
     * Saving no volume removes the secondary volumes of the paper (adding one goes through a
     * prepared statement, which the recording adapter does not run).
     */
    public function testSecretaryCanRemoveTheSecondaryVolumes(): void
    {
        $this->givenPaper();

        $result = $this->save($this->xhrPostRequest(['docid' => (string)self::DOCID], true));

        self::assertSame('1', $result->output);
        self::assertSame(200, $result->statusCode());
        self::assertSame(['DOCID = ' . self::DOCID], $this->otherVolumeDeletions());
    }

    public function testSavedVolumesAreConfirmedWhenTheStoredDocumentIsNotRebuilt(): void
    {
        $logHandler = new TestHandler();
        Zend_Registry::set('appLogger', new Logger('test', [$logHandler]));
        $this->givenPaperFoundOnce();

        $result = $this->save($this->xhrPostRequest(['docid' => (string)self::DOCID], true));

        self::assertSame('1', $result->output);
        self::assertSame(200, $result->statusCode());
        self::assertSame(['DOCID = ' . self::DOCID], $this->otherVolumeDeletions());
        self::assertTrue($logHandler->hasWarningThatContains('Stored document of the paper not refreshed'));
    }

    public function testSecondaryVolumesOfTheJournalAreSavedWithoutTheMasterVolume(): void
    {
        $this->db->recordPreparedStatements();
        $this->givenPaper();
        $this->givenOtherVolumeInTheJournal();

        $result = $this->save($this->xhrPostRequest(
            ['docid' => (string)self::DOCID, 'vids' => [(string)self::MASTER_VID, (string)self::OTHER_VID]],
            true
        ));

        self::assertSame(200, $result->statusCode());
        self::assertSame(['DOCID = ' . self::DOCID . ' AND VID NOT IN (' . self::OTHER_VID . ')'], $this->otherVolumeDeletions());
        self::assertSame([['docid' => self::DOCID, 'vid' => self::OTHER_VID]], $this->addedOtherVolumes());
        self::assertSame([], $this->loggedEvents());
    }

    public function testVolumeOfAnotherJournalIsAnsweredAsUnknown(): void
    {
        $this->givenPaper();

        $this->assertRefused($this->save(), 404);
        self::assertSame([[AccessLog::NOT_FOUND_MASKED, 'volume_not_in_journal']], $this->loggedEvents());
    }

    public function testEveryVolumeMustBeOfTheJournal(): void
    {
        $this->givenPaper();
        $this->givenOtherVolumeInTheJournal();

        $this->assertRefused($this->save($this->xhrPostRequest(
            ['docid' => (string)self::DOCID, 'vids' => [(string)self::OTHER_VID, '4']],
            true
        )), 404);
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function volumeListsThatAreNotLists(): iterable
    {
        yield 'single value' => [(string)self::OTHER_VID];
        yield 'negative id' => [['-3']];
        yield 'text' => [['three']];
        yield 'empty value' => [['']];
        yield 'nested list' => [[[(string)self::OTHER_VID]]];
    }

    #[DataProvider('volumeListsThatAreNotLists')]
    public function testVolumesMustBeAListOfVolumeIds(mixed $vids): void
    {
        $this->givenPaper();
        $this->givenOtherVolumeInTheJournal();

        $this->assertRefused($this->save($this->xhrPostRequest(['docid' => (string)self::DOCID, 'vids' => $vids], true)), 400);
    }

    public function testPostWithoutTokenIsRefusedBeforeLoadingThePaper(): void
    {
        $this->givenPaper();
        $this->givenOtherVolumeInTheJournal();

        $result = $this->save($this->xhrPostRequest(['docid' => (string)self::DOCID, 'vids' => [(string)self::OTHER_VID]]));

        $this->assertRefused($result);
        self::assertSame([], $this->db->queries());
    }

    public function testGetRequestIsRefused(): void
    {
        $this->givenPaper();
        $this->givenOtherVolumeInTheJournal();

        $this->assertRefused($this->save($this->getRequest(['docid' => (string)self::DOCID, 'vids' => [(string)self::OTHER_VID]])));
    }

    public function testUnknownPaperIsAnsweredAsUnknown(): void
    {
        $this->givenOtherVolumeInTheJournal();

        $this->assertRefused($this->save(), 404);
        self::assertSame([[AccessLog::NOT_FOUND_MASKED, 'paper_not_in_journal']], $this->loggedEvents());
    }

    public function testPaperThatIsNotAnIdIsAnsweredAsUnknown(): void
    {
        $this->givenPaper();
        $this->givenOtherVolumeInTheJournal();

        $this->assertRefused($this->save($this->xhrPostRequest(['docid' => [(string)self::DOCID], 'vids' => [(string)self::OTHER_VID]], true)), 404);
    }

    public function testUnassignedGuestEditorKeepsTheSecondaryVolumes(): void
    {
        $this->givenPaper();
        $this->givenOtherVolumeInTheJournal();
        $this->logInAs([Episciences_Acl::ROLE_GUEST_EDITOR]);

        $this->assertRefused($this->save());
        self::assertSame([[AccessLog::HTTP_FORBIDDEN, 'paper_permissions']], $this->loggedEvents());
    }

    public function testOwnSubmissionIsRefused(): void
    {
        $this->givenPaper(self::UID);
        $this->givenOtherVolumeInTheJournal();

        $this->assertRefused($this->save());
    }

    public function testPaperWithADeclaredConflictIsRefused(): void
    {
        $this->givenPaper();
        $this->givenOtherVolumeInTheJournal();
        $this->conflictAnswer = Episciences_Paper_Conflict::AVAILABLE_ANSWER['yes'];

        $this->assertRefused($this->save());
    }

    /**
     * The website cache is invalidated only when the Next.js front is on: the switch is a constant,
     * hence a process of its own.
     */
    #[RunInSeparateProcess]
    public function testWebsiteCacheFollowsTheSecondaryVolumes(): void
    {
        define('EPISCIENCES_ENABLE_NEXT_FRONT', true);
        $this->db->recordPreparedStatements();
        $this->givenPaper();
        $this->givenOtherVolumeInTheJournal();

        self::assertSame('1', $this->save()->output);

        self::assertNotSame([], $this->revalidationQueue?->dispatched);
    }

    #[RunInSeparateProcess]
    public function testWebsiteCacheIsKeptForAVolumeOfAnotherJournal(): void
    {
        define('EPISCIENCES_ENABLE_NEXT_FRONT', true);
        $this->givenPaper();

        $this->assertRefused($this->save(), 404);
    }
}
