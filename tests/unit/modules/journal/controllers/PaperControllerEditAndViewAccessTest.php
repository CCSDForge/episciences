<?php

declare(strict_types=1);

namespace unit\modules\journal\controllers;

use Ccsd_User_Models_UserMapper;
use Episciences\Messenger\Enqueue\BoundedRetryDispatcher;
use Episciences\Paper\PaperEditRefusal;
use Episciences\Security\AccessLog;
use Episciences\Solr\Indexing\Enqueue\SolrIndexing;
use Episciences\Solr\Indexing\Enqueue\SolrIndexQueuePort;
use Episciences_Acl;
use Episciences_CommentsManager;
use Episciences_Paper;
use Episciences_Paper_Authors_Repository;
use Episciences_Paper_Conflict;
use Episciences_PapersManager;
use Episciences_Repositories;
use Episciences_Repositories_Common;
use Episciences_Review;
use Episciences_User_Assignment;
use Episciences_User_AssignmentsManager;
use PaperController;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionProperty;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use unit\library\Episciences\Messenger\Enqueue\RestoresStaticQueuePort;
use unit\library\Episciences\Messenger\Enqueue\SpyEnqueueFailureStore;
use unit\library\Episciences\Messenger\Enqueue\SpyMessageBus;
use unit\library\Episciences\Security\SecurityLogCaptureTrait;
use unit\modules\ControllerTestCase;
use unit\modules\support\DispatchResult;
use Zend_Controller_Action_Helper_ViewRenderer;
use Zend_Controller_Action_HelperBroker;
use Zend_Controller_Front;
use Zend_Registry;

require_once APPLICATION_PATH . '/modules/journal/controllers/PaperController.php';

/**
 * Behavioral tests for PaperController metadata, master file, publication-process,
 * copy-editing new-version and public view endpoints.
 */
final class PaperControllerEditAndViewAccessTest extends ControllerTestCase
{
    use RestoresStaticQueuePort;
    use SecurityLogCaptureTrait;

    private const int DOCID = 200;
    private const int PAPERID = 200;
    private const int OWNER_UID = 1111;
    private const int EDITOR_UID = 5555;
    private const int REVIEWER_UID = 3333;
    private const int PCID = 8001;

    /** @var list<array{uid: int, role: string, status: string}> */
    private array $assignments = [];

    /** @var list<array{by: int, answer: string}> */
    private array $conflicts = [];

    /** @var list<array<string, mixed>> */
    private array $files = [];

    /** @var array<int, array<string, mixed>> */
    private array $commentsById = [];

    private bool $hadMetadataSources = false;

    private mixed $originalMetadataSources = null;

    private bool $hadReviewSettings = false;

    private mixed $originalReviewSettings = null;

    private bool $previousNoRender = false;

    protected function setUp(): void
    {
        $viewRenderer = Zend_Controller_Action_HelperBroker::getStaticHelper('viewRenderer');
        self::assertInstanceOf(Zend_Controller_Action_Helper_ViewRenderer::class, $viewRenderer);
        $this->previousNoRender = $viewRenderer->getNoRender();
        $viewRenderer->view?->clearVars();

        $registry = Zend_Registry::getInstance();
        $this->hadMetadataSources = $registry->isRegistered('metadataSources');
        $this->originalMetadataSources = $this->hadMetadataSources ? $registry->get('metadataSources') : null;
        $this->hadReviewSettings = $registry->isRegistered('reviewSettings');
        $this->originalReviewSettings = $this->hadReviewSettings ? $registry->get('reviewSettings') : null;

        Zend_Registry::set('metadataSources', self::defaultMetadataSources());
        self::resetRepositoriesCache();

        Episciences_CommentsManager::getCachePool()->clear();
        Episciences_User_AssignmentsManager::getCachePool()->clear();
        Episciences_Paper_Authors_Repository::setCachePool(new ArrayAdapter());
        self::seedMapperCache();

        $this->captureStaticQueuePort(SolrIndexing::class);
        SolrIndexing::setPort(new SolrIndexQueuePort(new BoundedRetryDispatcher(new SpyMessageBus(), new SpyEnqueueFailureStore())));

        $router = Zend_Controller_Front::getInstance()->getRouter();
        if (!$router->hasRoute('default')) {
            $router->addDefaultRoutes();
        }

        $this->assignments = [];
        $this->conflicts = [];
        $this->files = [];
        $this->commentsById = [];
        $_FILES = [];
        $this->requestToken();
    }

    protected function tearDown(): void
    {
        $viewRenderer = Zend_Controller_Action_HelperBroker::getStaticHelper('viewRenderer');
        self::assertInstanceOf(Zend_Controller_Action_Helper_ViewRenderer::class, $viewRenderer);
        $viewRenderer->setNoRender($this->previousNoRender);
        $_FILES = [];
        $_POST = [];
        self::clearMapperCache();
        Episciences_User_AssignmentsManager::getCachePool()->clear();
        Episciences_Paper_Authors_Repository::setCachePool(new ArrayAdapter());
        $this->restoreStaticQueuePort(SolrIndexing::class);

        $registry = Zend_Registry::getInstance();
        if ($this->hadMetadataSources) {
            $registry->set('metadataSources', $this->originalMetadataSources);
        } elseif ($registry->isRegistered('metadataSources')) {
            $registry->offsetUnset('metadataSources');
        }
        if ($this->hadReviewSettings) {
            $registry->set('reviewSettings', $this->originalReviewSettings);
        } elseif ($registry->isRegistered('reviewSettings')) {
            $registry->offsetUnset('reviewSettings');
        }
        self::resetRepositoriesCache();
    }

    // ==================================================================
    // updaterecorddataAction
    // ==================================================================

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function invalidIds(): iterable
    {
        yield 'zero' => ['0'];
        yield 'negative' => ['-1'];
        yield 'non-numeric' => ['abc'];
        yield 'array' => [['200']];
    }

    #[DataProvider('invalidIds')]
    public function testUpdateRecordDataMasksInvalidDocId(mixed $docid): void
    {
        $this->givenJournal();
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_SECRETARY]);

        $result = $this->dispatch(
            PaperController::class,
            'updaterecorddata',
            $this->xhrPostRequest(['docid' => $docid], true)
        );

        self::assertSame(404, $result->statusCode());
        self::assertSame([[AccessLog::NOT_FOUND_MASKED, 'paper_not_in_journal']], $this->loggedEvents());
        self::assertSame([], $this->db->selects());
    }

    public function testUpdateRecordDataMasksPaperOfAnotherJournal(): void
    {
        $this->givenJournal();
        $this->givenPaper(rvid: RVID + 1);
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_SECRETARY]);

        $result = $this->dispatch(
            PaperController::class,
            'updaterecorddata',
            $this->xhrPostRequest(['docid' => (string)self::DOCID], true)
        );

        self::assertSame(404, $result->statusCode());
        self::assertSame([[AccessLog::NOT_FOUND_MASKED, 'paper_not_in_journal']], $this->loggedEvents());
        $this->assertPaperQueriesScopedToCurrentJournal();
    }

    public function testUpdateRecordDataDeniesSecretaryWithConflict(): void
    {
        $this->givenJournal([Episciences_Review::SETTING_SYSTEM_IS_COI_ENABLED => '1']);
        $this->conflicts[] = ['by' => self::UID, 'answer' => Episciences_Paper_Conflict::AVAILABLE_ANSWER['yes']];
        $this->givenPaper();
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_SECRETARY], self::UID);

        $coiResult = $this->dispatch(
            PaperController::class,
            'updaterecorddata',
            $this->xhrPostRequest(['docid' => (string)self::DOCID], true)
        );
        self::assertSame(403, $coiResult->statusCode());
        self::assertSame([[AccessLog::HTTP_FORBIDDEN, PaperEditRefusal::CONFLICT_OF_INTEREST->value]], $this->loggedEvents());
        $this->assertNothingWritten();
    }

    public function testUpdateRecordDataDeniesDeletedPaperEvenForOwner(): void
    {
        $this->givenJournal();
        $this->givenPaper(status: Episciences_Paper::STATUS_DELETED);
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_AUTHOR], self::OWNER_UID);

        $deletedResult = $this->dispatch(
            PaperController::class,
            'updaterecorddata',
            $this->xhrPostRequest(['docid' => (string)self::DOCID], true)
        );
        self::assertSame(403, $deletedResult->statusCode());
        self::assertSame([[AccessLog::HTTP_FORBIDDEN, PaperEditRefusal::DELETED_OR_REMOVED->value]], $this->loggedEvents());
        $this->assertNothingWritten();
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function encapsulatedRoles(): iterable
    {
        yield 'unassigned guest editor' => [Episciences_Acl::ROLE_GUEST_EDITOR];
        yield 'encapsulated unassigned editor' => [Episciences_Acl::ROLE_EDITOR];
    }

    #[DataProvider('encapsulatedRoles')]
    public function testUpdateRecordDataDeniesUnassignedGuestEditorAndEncapsulatedEditor(string $role): void
    {
        $this->givenJournal([Episciences_Review::SETTING_ENCAPSULATE_EDITORS => '1']);
        $this->givenPaper();
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, $role]);

        $result = $this->dispatch(
            PaperController::class,
            'updaterecorddata',
            $this->xhrPostRequest(['docid' => (string)self::DOCID], true)
        );

        self::assertSame(403, $result->statusCode());
        $this->assertNothingWritten();
    }

    // ==================================================================
    // savemasterfileAction
    // ==================================================================

    public function testSaveMasterFileEnforcesMethodXhrValidIdsRvidConflictAndTargetFileOwnership(): void
    {
        $this->givenJournal();
        $this->givenZenodoPaperWithFiles();
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_SECRETARY]);

        $nonXhr = $this->dispatch(PaperController::class, 'savemasterfile', $this->postRequest(['docid' => (string)self::DOCID], true));
        self::assertSame(404, $nonXhr->statusCode());
        self::assertFalse($nonXhr->json()['success'] ?? true);

        $getReq = $this->getRequest(['docid' => (string)self::DOCID]);
        $getReq->setHeader('X-Requested-With', 'XMLHttpRequest');
        $nonPost = $this->dispatch(PaperController::class, 'savemasterfile', $getReq);
        self::assertSame(405, $nonPost->statusCode());

        $badId = $this->dispatch(PaperController::class, 'savemasterfile', $this->xhrPostRequest(['docid' => 'bad', 'master-file' => '2'], true));
        self::assertSame(400, $badId->statusCode());

        $badFileId = $this->dispatch(
            PaperController::class,
            'savemasterfile',
            $this->xhrPostRequest(['docid' => (string)self::DOCID, 'master-file' => '0'], true)
        );
        self::assertSame(400, $badFileId->statusCode());

        $otherPaperFile = $this->dispatch(
            PaperController::class,
            'savemasterfile',
            $this->xhrPostRequest(['docid' => (string)self::DOCID, 'master-file' => '99'], true)
        );
        self::assertSame(404, $otherPaperFile->statusCode());
        $this->assertNothingWritten();
    }

    public function testSaveMasterFileDeniesConflictOfInterestAndDeletedPaper(): void
    {
        $this->givenJournal([Episciences_Review::SETTING_SYSTEM_IS_COI_ENABLED => '1']);
        $this->conflicts[] = ['by' => self::UID, 'answer' => Episciences_Paper_Conflict::AVAILABLE_ANSWER['yes']];
        $this->givenZenodoPaperWithFiles();
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_SECRETARY], self::UID);

        $coi = $this->dispatch(
            PaperController::class,
            'savemasterfile',
            $this->xhrPostRequest(['docid' => (string)self::DOCID, 'master-file' => '2'], true)
        );
        self::assertSame(403, $coi->statusCode());
        $this->assertNothingWritten();
    }

    public function testSaveMasterFileDeniesDeletedPaperEvenForOwner(): void
    {
        $this->givenJournal();
        $this->givenZenodoPaperWithFiles(status: Episciences_Paper::STATUS_DELETED);
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_AUTHOR], self::OWNER_UID);

        $deleted = $this->dispatch(
            PaperController::class,
            'savemasterfile',
            $this->xhrPostRequest(['docid' => (string)self::DOCID, 'master-file' => '2'], true)
        );
        self::assertSame(403, $deleted->statusCode());
        $this->assertNothingWritten();
    }

    public function testSaveMasterFileUpdatesMainFlagInOrderAndSyncsJsonDocument(): void
    {
        $this->db->recordPreparedStatements();
        $this->givenJournal();
        $this->givenZenodoPaperWithFiles();
        $this->db->respondTo('/^INSERT INTO `' . preg_quote(T_PAPER_FILES, '/') . '`/i', [['affected' => 1]]);
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_AUTHOR], self::OWNER_UID);

        $result = $this->dispatch(
            PaperController::class,
            'savemasterfile',
            $this->xhrPostRequest(['docid' => (string)self::DOCID, 'master-file' => '2'], true)
        );

        self::assertSame(200, $result->statusCode());
        self::assertStringContainsString('application/json', (string)$result->header('Content-Type'));
        $json = $result->json();
        self::assertTrue($json['success'] ?? false);
        self::assertSame(2, $json['targetId'] ?? null);
        self::assertTrue($json['isJsonDocumentUpdated'] ?? false);

        $writeQueries = array_values(array_filter(
            $this->db->queries(),
            static fn(array $q): bool => str_contains($q['sql'], 'INSERT INTO `' . T_PAPER_FILES . '`')
                || str_contains($q['sql'], 'JSON_SET')
        ));
        self::assertCount(3, $writeQueries);
        // Previous main file is cleared before the new main file is flagged, then JSON_SET runs last
        self::assertStringContainsString("'0')", $writeQueries[0]['sql']);
        self::assertStringContainsString("'1')", $writeQueries[1]['sql']);
        self::assertStringContainsString('JSON_SET', $writeQueries[2]['sql']);
        self::assertSame('$.database.current.mainPdfUrl', $writeQueries[2]['bind'][0] ?? null);
    }

    public function testSaveMasterFilePreservesSavedFlagWhenJsonSyncThrows(): void
    {
        // Prepared statements disabled on purpose so updateNestedJsonDocument throws
        $this->givenJournal();
        $this->givenZenodoPaperWithFiles();
        $this->db->respondTo('/^INSERT INTO `' . preg_quote(T_PAPER_FILES, '/') . '`/i', [['affected' => 1]]);
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_AUTHOR], self::OWNER_UID);

        $warnings = [];
        set_error_handler(static function (int $errno, string $errstr) use (&$warnings): bool {
            $warnings[] = $errstr;
            return true;
        });
        try {
            $result = $this->dispatch(
                PaperController::class,
                'savemasterfile',
                $this->xhrPostRequest(['docid' => (string)self::DOCID, 'master-file' => '2'], true)
            );
        } finally {
            restore_error_handler();
        }

        self::assertSame(200, $result->statusCode());
        $json = $result->json();
        self::assertTrue($json['success'] ?? false);
        self::assertFalse($json['isJsonDocumentUpdated'] ?? true);
        self::assertNotEmpty($warnings);
    }

    public function testSaveMasterFileMasksOtherJournalPaper(): void
    {
        $this->givenJournal();
        $this->givenZenodoPaperWithFiles(rvid: RVID + 1);
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_SECRETARY]);

        $result = $this->saveMasterFile('2');

        self::assertSame(404, $result->statusCode());
        self::assertSame([[AccessLog::NOT_FOUND_MASKED, 'paper_not_in_journal']], $this->loggedEvents());
        $this->assertNothingWritten();
    }

    public function testSaveMasterFileSucceedsWithoutWritingWhenTheFileIsAlreadyTheMainOne(): void
    {
        $this->givenJournal();
        $this->givenZenodoPaperWithFiles();
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_AUTHOR], self::OWNER_UID);

        $result = $this->saveMasterFile('1');

        self::assertSame(200, $result->statusCode());
        self::assertSame(['success' => true, 'targetId' => 1], $result->json());
        $this->assertNothingWritten();
    }

    public function testTheManuscriptOfATemporaryVersionIsRecordedInPlaceOfThePreviousOne(): void
    {
        $this->givenJournal();
        $this->givenTemporaryVersion();
        $this->db->respondTo('/^INSERT INTO `' . preg_quote(T_PAPER_FILES, '/') . '`/i', [['affected' => 1]]);
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_SECRETARY]);
        $path = $this->writeTemporaryVersionFile('answer.pdf');

        try {
            $result = $this->saveMasterFile('answer.pdf');
        } finally {
            unlink($path);
        }

        self::assertSame(200, $result->statusCode());
        self::assertSame(['success' => true, 'targetId' => 'answer.pdf'], $result->json());
        $writes = array_values(array_filter(
            $this->db->queries(),
            static fn(array $q): bool => str_contains($q['sql'], 'INSERT INTO `' . T_PAPER_FILES . '`')
                || str_contains($q['sql'], 'JSON_SET')
        ));
        // The JSON document is left alone: a temporary version has no main PDF URL
        self::assertCount(1, $writes);
        self::assertStringContainsString("'answer.pdf'", $writes[0]['sql']);
        self::assertStringContainsString("'1')", $writes[0]['sql']);
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function unusableManuscriptProvider(): iterable
    {
        yield 'no name' => ['', 400];
        yield 'not a file of the version' => ['other.pdf', 404];
        yield 'directory part' => ['../answer.pdf', 404];
        yield 'file missing on the disk' => ['main.pdf', 404];
    }

    #[DataProvider('unusableManuscriptProvider')]
    public function testAnUnusableManuscriptIsRefused(string $name, int $expectedStatus): void
    {
        $this->givenJournal();
        $this->givenTemporaryVersion();
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_SECRETARY]);

        $result = $this->saveMasterFile($name);

        self::assertSame($expectedStatus, $result->statusCode());
        self::assertFalse($result->json()['success'] ?? true);
        $this->assertNothingWritten();
    }

    public function testAManuscriptThatCannotBeRecordedIsAServerError(): void
    {
        $this->givenJournal();
        $this->givenTemporaryVersion();
        // No row affected by the insertion
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_SECRETARY]);
        $path = $this->writeTemporaryVersionFile('answer.pdf');

        try {
            $result = $this->saveMasterFile('answer.pdf');
        } finally {
            unlink($path);
        }

        self::assertSame(500, $result->statusCode());
        self::assertFalse($result->json()['success'] ?? true);
    }

    public function testAReviewerMayNotDesignateTheManuscript(): void
    {
        $this->givenJournal();
        $this->givenTemporaryVersion();
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_REVIEWER], self::REVIEWER_UID);

        self::assertSame(403, $this->saveMasterFile('answer.pdf')->statusCode());
        $this->assertNothingWritten();
    }

    private function saveMasterFile(string $file): DispatchResult
    {
        return $this->dispatch(
            PaperController::class,
            'savemasterfile',
            $this->xhrPostRequest(['docid' => (string)self::DOCID, 'master-file' => $file], true)
        );
    }

    private function givenTemporaryVersion(): void
    {
        $this->givenPaper(identifier: self::PAPERID . '/["main.pdf","answer.pdf"]', repoId: 0);
    }

    private function writeTemporaryVersionFile(string $name): string
    {
        $directory = Episciences_PapersManager::buildDocumentPath(self::PAPERID) . '/tmp';
        if (!is_dir($directory)) {
            mkdir($directory, 0775, true);
        }
        file_put_contents($directory . '/' . $name, 'content');

        return $directory . '/' . $name;
    }

    // ==================================================================
    // abandonpublicationprocessAction & continuepublicationprocessAction
    // ==================================================================

    public function testAbandonAndContinueMaskInvalidOrOtherJournalDocId(): void
    {
        $this->givenJournal();
        $this->givenPaper(rvid: RVID + 1, status: Episciences_Paper::STATUS_ABANDONED);
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_SECRETARY]);

        foreach (['abandonpublicationprocess', 'continuepublicationprocess'] as $action) {
            $badId = $this->dispatch(PaperController::class, $action, $this->getRequest(['docid' => 'invalid']));
            self::assertSame(404, $badId->statusCode());

            $otherJournal = $this->dispatch(PaperController::class, $action, $this->getRequest(['docid' => (string)self::DOCID]));
            self::assertSame(404, $otherJournal->statusCode());
        }
        $this->assertPaperQueriesScopedToCurrentJournal();
    }

    public function testAbandonRefusesPublishedStatusEvenForSecretary(): void
    {
        $this->givenJournal();
        $this->givenPaper(status: Episciences_Paper::STATUS_PUBLISHED);
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_SECRETARY]);
        $published = $this->dispatch(PaperController::class, 'abandonpublicationprocess', $this->getRequest(['docid' => (string)self::DOCID]));
        self::assertSame(403, $published->statusCode());
    }

    public function testAbandonRefusesSecretaryWithConflictOfInterest(): void
    {
        $this->givenJournal([Episciences_Review::SETTING_SYSTEM_IS_COI_ENABLED => '1']);
        $this->conflicts[] = ['by' => self::UID, 'answer' => Episciences_Paper_Conflict::AVAILABLE_ANSWER['yes']];
        $this->givenPaper(status: Episciences_Paper::STATUS_SUBMITTED);
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_SECRETARY], self::UID);
        $coi = $this->dispatch(PaperController::class, 'abandonpublicationprocess', $this->getRequest(['docid' => (string)self::DOCID]));
        self::assertSame(403, $coi->statusCode());
    }

    public function testAbandonEnforcesOwnerSettingWhenDisabled(): void
    {
        $this->givenJournal([Episciences_Review::SETTING_CAN_ABANDON_CONTINUE_PUBLICATION_PROCESS => '0']);
        $this->givenPaper(status: Episciences_Paper::STATUS_SUBMITTED);
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_AUTHOR], self::OWNER_UID);
        self::assertSame(403, $this->dispatch(PaperController::class, 'abandonpublicationprocess', $this->getRequest(['docid' => (string)self::DOCID]))->statusCode());
    }

    public function testAbandonAllowsOwnerWhenSettingIsEnabled(): void
    {
        $this->givenJournal([Episciences_Review::SETTING_CAN_ABANDON_CONTINUE_PUBLICATION_PROCESS => '1']);
        $this->givenPaper(status: Episciences_Paper::STATUS_SUBMITTED);
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_AUTHOR], self::OWNER_UID);
        $allowedOwner = $this->dispatch(PaperController::class, 'abandonpublicationprocess', $this->getRequest(['docid' => (string)self::DOCID]));
        self::assertSame(200, $allowedOwner->statusCode());
    }

    public function testContinueRefusesSecretaryWhoOwnsThePaper(): void
    {
        $this->givenJournal();
        $this->givenPaper(status: Episciences_Paper::STATUS_ABANDONED, ownerUid: self::UID);
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_SECRETARY], self::UID);
        $ownPaper = $this->dispatch(PaperController::class, 'continuepublicationprocess', $this->getRequest(['docid' => (string)self::DOCID]));
        self::assertSame(403, $ownPaper->statusCode());
    }

    public function testContinueRefusesSecretaryWithConflictOfInterest(): void
    {
        $this->givenJournal([Episciences_Review::SETTING_SYSTEM_IS_COI_ENABLED => '1']);
        $this->conflicts[] = ['by' => self::UID, 'answer' => Episciences_Paper_Conflict::AVAILABLE_ANSWER['yes']];
        $this->givenPaper(status: Episciences_Paper::STATUS_ABANDONED, ownerUid: self::OWNER_UID);
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_SECRETARY], self::UID);
        $coi = $this->dispatch(PaperController::class, 'continuepublicationprocess', $this->getRequest(['docid' => (string)self::DOCID]));
        self::assertSame(403, $coi->statusCode());
    }

    public function testContinueRefusesNonAbandonedPaper(): void
    {
        $this->givenJournal();
        $this->givenPaper(status: Episciences_Paper::STATUS_SUBMITTED, ownerUid: self::OWNER_UID);
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_SECRETARY], self::UID);
        $notAbandoned = $this->dispatch(PaperController::class, 'continuepublicationprocess', $this->getRequest(['docid' => (string)self::DOCID]));
        self::assertSame(403, $notAbandoned->statusCode());
    }

    // ==================================================================
    // savenewversionAction (copy-editing branch)
    // ==================================================================

    public function testSaveNewVersionRequiresPostMethod(): void
    {
        $this->givenJournal();
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_SECRETARY]);

        $result = $this->dispatch(
            PaperController::class,
            'savenewversion',
            $this->getRequest([], ['docid' => (string)self::DOCID, 'pcid' => (string)self::PCID])
        );

        self::assertSame(405, $result->statusCode());
        self::assertSame([], $this->db->selects());
    }

    public function testSaveNewVersionCopyEditingBranchDeniesUnassignedGuestEditor(): void
    {
        $this->givenJournal([Episciences_Review::SETTING_REPOSITORIES => '[1]']);
        $this->givenCopyEditingPaper();
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_GUEST_EDITOR]);
        $unassignedGuest = $this->dispatch(
            PaperController::class,
            'savenewversion',
            $this->postRequest([])->setQuery(['docid' => (string)self::DOCID, 'pcid' => (string)self::PCID])
        );
        self::assertSame(403, $unassignedGuest->statusCode());
        $this->assertPaperQueriesScopedToCurrentJournal();
    }

    public function testSaveNewVersionCopyEditingBranchDeniesSecretaryWithConflict(): void
    {
        $this->givenJournal([
            Episciences_Review::SETTING_REPOSITORIES => '[1]',
            Episciences_Review::SETTING_SYSTEM_IS_COI_ENABLED => '1',
        ]);
        $this->conflicts[] = ['by' => self::UID, 'answer' => Episciences_Paper_Conflict::AVAILABLE_ANSWER['yes']];
        $this->givenCopyEditingPaper();
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_SECRETARY], self::UID);
        $coiSecretary = $this->dispatch(
            PaperController::class,
            'savenewversion',
            $this->postRequest([])->setQuery(['docid' => (string)self::DOCID, 'pcid' => (string)self::PCID])
        );
        self::assertSame(403, $coiSecretary->statusCode());
    }

    public function testSaveNewVersionCopyEditingBranchDeniesDeletedPaper(): void
    {
        $this->givenJournal([Episciences_Review::SETTING_REPOSITORIES => '[1]']);
        $this->givenCopyEditingPaper(status: Episciences_Paper::STATUS_DELETED);
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_AUTHOR], self::OWNER_UID);
        $deleted = $this->dispatch(
            PaperController::class,
            'savenewversion',
            $this->postRequest([])->setQuery(['docid' => (string)self::DOCID, 'pcid' => (string)self::PCID])
        );
        self::assertSame(403, $deleted->statusCode());
    }

    // ==================================================================
    // postorcidauthorAction, getaffiliationsbyauthorAction, addaffiliationsauthorAction
    // ==================================================================

    public function testPostOrcidEnforcesXhrPostValidJsonRvidAndConflictOfInterest(): void
    {
        $this->givenJournal([Episciences_Review::SETTING_SYSTEM_IS_COI_ENABLED => '1']);
        $this->conflicts[] = ['by' => self::UID, 'answer' => Episciences_Paper_Conflict::AVAILABLE_ANSWER['yes']];
        $this->givenPaper();
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_SECRETARY], self::UID);

        $nonXhr = $this->dispatch(PaperController::class, 'postorcidauthor', $this->postRequest([], true));
        self::assertSame(404, $nonXhr->statusCode());

        $getReq = $this->getRequest();
        $getReq->setHeader('X-Requested-With', 'XMLHttpRequest');
        $nonPost = $this->dispatch(PaperController::class, 'postorcidauthor', $getReq);
        self::assertSame(405, $nonPost->statusCode());

        $badJson = $this->xhrPostRequest([], true);
        $badJson->setRawBody('{not-json');
        self::assertSame(400, $this->dispatch(PaperController::class, 'postorcidauthor', $badJson)->statusCode());

        $coiReq = $this->xhrPostRequest([], true);
        $coiReq->setRawBody(json_encode(['docid' => self::DOCID, 'authors' => []], JSON_THROW_ON_ERROR));
        $refused = $this->dispatch(PaperController::class, 'postorcidauthor', $coiReq);
        self::assertSame(403, $refused->statusCode());
        // XHR refusal: JSON message read by the caller, no flash message for the next page
        $refusalBody = json_decode($refused->body(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($refusalBody);
        self::assertNotSame('', $refusalBody['message'] ?? '');
        self::assertFalse(
            \Zend_Controller_Action_HelperBroker::getStaticHelper('FlashMessenger')
                ->setNamespace(\Ccsd_View_Helper_DisplayFlashMessages::MSG_ERROR)
                ->hasCurrentMessages()
        );
        $this->assertNothingWritten();
    }

    public function testGetAffiliationsAndAddAffiliationsEnforceXhrPostAndConflictOfInterest(): void
    {
        $this->givenJournal([Episciences_Review::SETTING_SYSTEM_IS_COI_ENABLED => '1']);
        $this->conflicts[] = ['by' => self::UID, 'answer' => Episciences_Paper_Conflict::AVAILABLE_ANSWER['yes']];
        $this->givenPaper();
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_SECRETARY], self::UID);

        $nonXhr = $this->dispatch(PaperController::class, 'getaffiliationsbyauthor', $this->postRequest());
        self::assertSame(404, $nonXhr->statusCode());

        $getAff = $this->xhrPostRequest();
        $getAff->setRawBody(json_encode(['paperId' => self::PAPERID, 'idAuthor' => '0'], JSON_THROW_ON_ERROR));
        self::assertSame(403, $this->dispatch(PaperController::class, 'getaffiliationsbyauthor', $getAff)->statusCode());

        $addAff = $this->dispatch(
            PaperController::class,
            'addaffiliationsauthor',
            $this->postRequest(['paperidauthors' => (string)self::PAPERID], true)
        );
        self::assertSame(403, $addAff->statusCode());

        $badAddAff = $this->dispatch(
            PaperController::class,
            'addaffiliationsauthor',
            $this->postRequest(['paperidauthors' => 'abc'], true)
        );
        self::assertSame(403, $badAddAff->statusCode());
        $this->assertPaperQueriesScopedToCurrentJournal();
        $this->assertNothingWritten();
    }

    // ==================================================================
    // viewAction & saveReply
    // ==================================================================

    public function testViewMasksInvalidAndOtherJournalPaper(): void
    {
        $this->givenJournal();
        $this->givenPaper(rvid: RVID + 1);
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_SECRETARY]);

        $invalid = $this->dispatch(PaperController::class, 'view', $this->getRequest([], ['id' => 'invalid']));
        self::assertSame(404, $invalid->statusCode());
        self::assertSame([], $this->db->selects());

        $otherJournal = $this->dispatch(PaperController::class, 'view', $this->getRequest([], ['id' => (string)self::DOCID]));
        self::assertSame(404, $otherJournal->statusCode());
        $this->assertPaperQueriesScopedToCurrentJournal();
    }

    public function testViewRedirectsUnpublishedDataDescriptorBeforeUploadFormRuns(): void
    {
        $this->givenJournal([Episciences_Review::SETTING_REPOSITORIES => '[1]']);
        $this->givenDataDescriptorPaper(status: Episciences_Paper::STATUS_SUBMITTED);
        // Unrelated member on an unpublished dataset paper
        $this->logInAs([Episciences_Acl::ROLE_MEMBER], 9999);

        $_FILES = ['file' => ['size' => 128, 'name' => 'dd.pdf', 'tmp_name' => '/nonexistent', 'error' => 0]];
        $request = $this->postRequest(['postDdNewVersion' => '1']);
        $request->setParam('id', (string)self::DOCID);

        $result = $this->dispatch(PaperController::class, 'view', $request);

        self::assertSame('/', $result->redirectUrl());
        self::assertNull($result->view?->ddNewVersionForm);
        self::assertNull($result->view?->isAllowedToAddNewVersion);
    }

    public function testViewDeniesDataDescriptorUploadForSecretaryWithConflict(): void
    {
        $this->givenJournal([
            Episciences_Review::SETTING_REPOSITORIES => '[1]',
            Episciences_Review::SETTING_SYSTEM_IS_COI_ENABLED => '1',
        ]);
        $this->conflicts[] = ['by' => self::UID, 'answer' => Episciences_Paper_Conflict::AVAILABLE_ANSWER['yes']];
        $this->givenDataDescriptorPaper(status: Episciences_Paper::STATUS_PUBLISHED);
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_SECRETARY], self::UID);

        $result = $this->dispatch(PaperController::class, 'view', $this->getRequest([], ['id' => (string)self::DOCID]));

        self::assertNull($result->redirectUrl());
        self::assertFalse($result->view?->isAllowedToAddNewVersion);
    }

    public function testViewHidesCoverLetterWhenUserHasConflictOfInterest(): void
    {
        $this->givenJournal([
            Episciences_Review::SETTING_REPOSITORIES => '[1]',
            Episciences_Review::SETTING_SYSTEM_IS_COI_ENABLED => '1',
        ]);
        $this->conflicts[] = ['by' => self::UID, 'answer' => Episciences_Paper_Conflict::AVAILABLE_ANSWER['yes']];
        $this->commentsById = [
            900 => [
                'PCID' => 900,
                'PARENTID' => null,
                'TYPE' => Episciences_CommentsManager::TYPE_AUTHOR_COMMENT,
                'DOCID' => self::DOCID,
                'UID' => self::OWNER_UID,
                'SCREEN_NAME' => 'Author',
                'MESSAGE' => 'Private cover letter',
                'FILE' => null,
                'OPTIONS' => null,
                'DEADLINE' => null,
                'WHEN' => '2026-01-01 00:00:00',
            ],
        ];
        // Published paper with COI: secretary stays on public view, cover letter must be empty
        $this->givenViewPaper(status: Episciences_Paper::STATUS_PUBLISHED);
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_SECRETARY], self::UID);

        $result = $this->dispatch(PaperController::class, 'view', $this->getRequest([], ['id' => (string)self::DOCID]));

        self::assertNull($result->redirectUrl());
        self::assertNotNull($result->view);
        self::assertTrue($result->view->isConflictDetected);
        self::assertSame([], $result->view->author_comments);
    }

    public function testViewBlocksCommentRepliesFromEditorAndFromAnotherPaper(): void
    {
        $this->givenJournal([Episciences_Review::SETTING_REPOSITORIES => '[1]']);
        $this->assignments[] = ['uid' => self::EDITOR_UID, 'role' => Episciences_User_Assignment::ROLE_EDITOR, 'status' => Episciences_User_Assignment::STATUS_ACTIVE];
        $this->commentsById = [
            501 => [
                'PCID' => 501,
                'PARENTID' => null,
                'TYPE' => Episciences_CommentsManager::TYPE_INFO_REQUEST,
                'DOCID' => self::DOCID,
                'UID' => self::REVIEWER_UID,
                'ALIAS' => '1',
                'SCREEN_NAME' => 'Reviewer',
                'MESSAGE' => 'Clarify theorem 1',
                'FILE' => null,
                'OPTIONS' => null,
                'DEADLINE' => null,
                'WHEN' => '2026-01-01 00:00:00',
            ],
        ];
        $this->givenViewPaper(status: Episciences_Paper::STATUS_BEING_REVIEWED);
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_EDITOR], self::EDITOR_UID);

        $request = $this->postRequest([
            'postReply_501' => '1',
            'comment_501' => 'Editor reply attempt',
        ]);
        $request->setParam('id', (string)self::DOCID);

        $result = $this->dispatch(PaperController::class, 'view', $request);

        self::assertNull($result->redirectUrl());
        self::assertNull($result->view?->replyForms);
        $this->assertNothingWritten();
    }

    public function testViewDirectSaveReplyRequiresInfoRequestBelongingToPaper(): void
    {
        $this->givenJournal([Episciences_Review::SETTING_REPOSITORIES => '[1]']);
        $this->commentsById = [
            502 => [
                'PCID' => 502,
                'PARENTID' => null,
                'TYPE' => Episciences_CommentsManager::TYPE_INFO_REQUEST,
                'DOCID' => self::DOCID + 1,
                'UID' => self::REVIEWER_UID,
                'SCREEN_NAME' => 'Reviewer',
                'MESSAGE' => 'Other paper question',
                'FILE' => null,
                'OPTIONS' => null,
                'DEADLINE' => null,
                'WHEN' => '2026-01-01 00:00:00',
            ],
            503 => [
                'PCID' => 503,
                'PARENTID' => null,
                'TYPE' => Episciences_CommentsManager::TYPE_AUTHOR_COMMENT,
                'DOCID' => self::DOCID,
                'UID' => self::REVIEWER_UID,
                'SCREEN_NAME' => 'Author',
                'MESSAGE' => 'Not an info request',
                'FILE' => null,
                'OPTIONS' => null,
                'DEADLINE' => null,
                'WHEN' => '2026-01-01 00:00:00',
            ],
            504 => [
                'PCID' => 504,
                'PARENTID' => null,
                'TYPE' => Episciences_CommentsManager::TYPE_INFO_REQUEST,
                'DOCID' => self::DOCID,
                'UID' => self::OWNER_UID,
                'SCREEN_NAME' => 'Owner',
                'MESSAGE' => 'Own comment',
                'FILE' => null,
                'OPTIONS' => null,
                'DEADLINE' => null,
                'WHEN' => '2026-01-01 00:00:00',
            ],
        ];
        $this->givenViewPaper(status: Episciences_Paper::STATUS_BEING_REVIEWED);
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_AUTHOR], self::OWNER_UID);

        $paper = Episciences_PapersManager::get(self::DOCID, false, RVID);
        self::assertInstanceOf(Episciences_Paper::class, $paper);

        $controller = new ReplyProbePaperController(
            $this->postRequest([
                'comment_502' => 'Answer',
                'comment_503' => 'Answer',
                'comment_504' => 'Answer',
            ]),
            new \Zend_Controller_Response_HttpTestCase()
        );

        self::assertFalse($controller->probeSaveReply(502, $paper));
        self::assertFalse($controller->probeSaveReply(503, $paper));
        self::assertFalse($controller->probeSaveReply(504, $paper));
        $this->assertNothingWritten();
    }

    public function testReviewerRepliesToContributorToReviewerComment(): void
    {
        $this->givenJournal([Episciences_Review::SETTING_REPOSITORIES => '[1]']);
        $this->assignments[] = ['uid' => self::REVIEWER_UID, 'role' => Episciences_User_Assignment::ROLE_REVIEWER, 'status' => Episciences_User_Assignment::STATUS_ACTIVE];
        $this->commentsById = [
            505 => [
                'PCID' => 505,
                'PARENTID' => null,
                'TYPE' => Episciences_CommentsManager::TYPE_CONTRIBUTOR_TO_REVIEWER,
                'DOCID' => self::DOCID,
                'UID' => self::OWNER_UID,
                'SCREEN_NAME' => 'Author',
                'MESSAGE' => 'Note for the reviewers',
                'FILE' => null,
                'OPTIONS' => null,
                'DEADLINE' => null,
                'WHEN' => '2026-01-01 00:00:00',
            ],
        ];
        // The notification of the reply looks the journal up by its code
        $this->db->respondTo('/FROM `REVIEW` WHERE \\(CODE = /', [['RVID' => RVID, 'CODE' => 'unittests', 'NAME' => 'Unit tests', 'STATUS' => 1]]);
        $this->givenViewPaper(status: Episciences_Paper::STATUS_BEING_REVIEWED);
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_REVIEWER], self::REVIEWER_UID);

        $paper = Episciences_PapersManager::get(self::DOCID, false, RVID);
        self::assertInstanceOf(Episciences_Paper::class, $paper);

        $controller = new ReplyProbePaperController(
            $this->postRequest(['comment_505' => 'Thanks, noted']),
            new \Zend_Controller_Response_HttpTestCase()
        );
        $controller->probeSaveReply(505, $paper);

        self::assertNotContains([AccessLog::ACCESS_REDIRECTED, 'comment_reply_not_allowed'], $this->loggedEvents());
        $parentIds = array_map(
            static fn(array $insert): mixed => $insert['values']['PARENTID'] ?? null,
            $this->db->inserts()
        );
        self::assertContains(505, $parentIds);
    }

    // ==================================================================
    // viewAction & conflict of interest declaration
    // ==================================================================

    public function testViewShowsOnlyRecordFilesAndDatasetsToStaffWithDeclaredConflict(): void
    {
        $this->givenJournal([Episciences_Review::SETTING_SYSTEM_IS_COI_ENABLED => '1']);
        $this->conflicts[] = ['by' => self::UID, 'answer' => Episciences_Paper_Conflict::AVAILABLE_ANSWER['yes']];
        $this->givenZenodoPaperWithFiles(status: Episciences_Paper::STATUS_BEING_REVIEWED);
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_SECRETARY], self::UID);

        $result = $this->dispatch(PaperController::class, 'view', $this->getRequest([], ['id' => (string)self::DOCID]));

        self::assertNull($result->redirectUrl());
        self::assertNotNull($result->view);
        self::assertSame(self::DOCID, $result->view->paper?->getDocid());
        self::assertStringContainsString('id="paper-files"', $result->body());
        self::assertStringContainsString('old.pdf', $result->body());
        self::assertNull($result->view->versions);
        self::assertNull($result->view->reports);
        self::assertNull($result->view->comments);
        self::assertNull($result->view->author_comments);
        self::assertNull($result->view->copyEditingDemands);
        self::assertNull($result->view->revision_requests);
        self::assertNull($result->view->isAllowedToSeeNoPublicDetails);
        self::assertStringNotContainsString('id="copy-editing"', $result->body());
        self::assertStringNotContainsString('id="ratings"', $result->body());
        $this->assertNothingWritten();
    }

    public function testViewSendsStaffWithoutConflictAnswerToTheDeclarationForm(): void
    {
        $this->givenJournal([Episciences_Review::SETTING_SYSTEM_IS_COI_ENABLED => '1']);
        $this->givenViewPaper(status: Episciences_Paper::STATUS_BEING_REVIEWED);
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_SECRETARY], self::UID);

        $result = $this->dispatch(PaperController::class, 'view', $this->getRequest([], ['id' => (string)self::DOCID]));

        self::assertSame('/coi/report?id=' . self::DOCID, $result->redirectUrl());
        self::assertNull($result->view?->versions);
        $this->assertNothingWritten();
    }

    public function testViewShowsTheSummaryToStaffCoAuthorOfAnotherVersionWithoutConflictAnswer(): void
    {
        $this->givenJournal([Episciences_Review::SETTING_SYSTEM_IS_COI_ENABLED => '1']);
        $this->coAuthoredDocIds = [self::DOCID]; // no co-author assignment on this version
        $this->givenZenodoPaperWithFiles(status: Episciences_Paper::STATUS_BEING_REVIEWED);
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_SECRETARY], self::UID);

        $result = $this->dispatch(PaperController::class, 'view', $this->getRequest([], ['id' => (string)self::DOCID]));

        self::assertNull($result->redirectUrl());
        self::assertStringContainsString('id="paper-files"', $result->body());
        self::assertNull($result->view?->versions);
        self::assertNull($result->view?->reports);
        self::assertNull($result->view?->author_comments);
        $this->assertNothingWritten();
    }

    public function testViewSwitchesBackToTheOriginalAccountExpectedToAnswerTheDeclaration(): void
    {
        $this->givenJournal([Episciences_Review::SETTING_SYSTEM_IS_COI_ENABLED => '1']);
        $this->conflicts[] = ['by' => self::EDITOR_UID, 'answer' => Episciences_Paper_Conflict::AVAILABLE_ANSWER['no']];
        $this->givenViewPaper(status: Episciences_Paper::STATUS_BEING_REVIEWED);
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_SECRETARY], self::UID);
        $this->impersonate([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_SECRETARY], self::EDITOR_UID);

        $result = $this->dispatch(PaperController::class, 'view', $this->getRequest([], ['id' => (string)self::DOCID]));

        self::assertSame('/coi/report?id=' . self::DOCID, $result->redirectUrl());
        self::assertSame(self::UID, (int)\Episciences_Auth::getUid());
        self::assertFalse(\Episciences_Auth::isImpersonating());
        self::assertNull($result->view?->versions);
        $flashMessenger = Zend_Controller_Action_HelperBroker::getStaticHelper('FlashMessenger')->setNamespace('warning');
        self::assertTrue($flashMessenger->hasCurrentMessages());
        $flashMessenger->clearCurrentMessages();
        $flashMessenger->clearMessages();
    }

    /**
     * @return iterable<string, array{bool, ?string}>
     */
    public static function fullPageCases(): iterable
    {
        yield 'no conflict declared' => [true, Episciences_Paper_Conflict::AVAILABLE_ANSWER['no']];
        yield 'declaration disabled' => [false, null];
    }

    #[DataProvider('fullPageCases')]
    public function testViewShowsTheFullPageToStaffWithoutConflict(bool $isCoiEnabled, ?string $answer): void
    {
        $this->givenJournal([Episciences_Review::SETTING_SYSTEM_IS_COI_ENABLED => $isCoiEnabled ? '1' : '0']);
        if ($answer !== null) {
            $this->conflicts[] = ['by' => self::UID, 'answer' => $answer];
        }
        $this->givenViewPaper(status: Episciences_Paper::STATUS_BEING_REVIEWED);
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_SECRETARY], self::UID);

        $result = $this->dispatch(PaperController::class, 'view', $this->getRequest([], ['id' => (string)self::DOCID]));

        $this->assertFullPage($result);
        self::assertTrue($result->view?->isAllowedToSeeNoPublicDetails);
    }

    public function testViewShowsTheFullPageToTheOwnerWhoIsAlsoStaff(): void
    {
        $this->givenJournal([Episciences_Review::SETTING_SYSTEM_IS_COI_ENABLED => '1']);
        $this->givenViewPaper(status: Episciences_Paper::STATUS_BEING_REVIEWED);
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_SECRETARY], self::OWNER_UID);

        $result = $this->dispatch(PaperController::class, 'view', $this->getRequest([], ['id' => (string)self::DOCID]));

        $this->assertFullPage($result);
    }

    public function testViewShowsTheFullPageToTheReviewerWhoIsAlsoStaff(): void
    {
        $this->givenJournal([Episciences_Review::SETTING_SYSTEM_IS_COI_ENABLED => '1']);
        $this->assignments[] = ['uid' => self::REVIEWER_UID, 'role' => Episciences_User_Assignment::ROLE_REVIEWER, 'status' => Episciences_User_Assignment::STATUS_ACTIVE];
        $this->givenViewPaper(status: Episciences_Paper::STATUS_BEING_REVIEWED);
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_SECRETARY], self::REVIEWER_UID);

        $result = $this->dispatch(PaperController::class, 'view', $this->getRequest([], ['id' => (string)self::DOCID]));

        $this->assertFullPage($result);
    }

    public function testViewShowsTheFullPageToAnAdministratorWithoutConflictAnswer(): void
    {
        $this->givenJournal([Episciences_Review::SETTING_SYSTEM_IS_COI_ENABLED => '1']);
        $this->givenViewPaper(status: Episciences_Paper::STATUS_BEING_REVIEWED);
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_ADMIN], self::UID);

        $result = $this->dispatch(PaperController::class, 'view', $this->getRequest([], ['id' => (string)self::DOCID]));

        $this->assertFullPage($result);
    }

    public function testViewShowsThePublishedPageToStaffWithoutConflictAnswer(): void
    {
        $this->givenJournal([Episciences_Review::SETTING_SYSTEM_IS_COI_ENABLED => '1']);
        $this->givenViewPaper(status: Episciences_Paper::STATUS_PUBLISHED);
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_SECRETARY], self::UID);

        $result = $this->dispatch(PaperController::class, 'view', $this->getRequest([], ['id' => (string)self::DOCID]));

        $this->assertFullPage($result);
    }

    private function assertFullPage(\unit\modules\support\DispatchResult $result): void
    {
        self::assertNull($result->redirectUrl());
        self::assertNotNull($result->view);
        self::assertIsArray($result->view->versions);
        self::assertIsArray($result->view->comments);
        self::assertIsArray($result->view->copyEditingDemands);
    }

    // ==================================================================
    // Fixtures
    // ==================================================================

    private function givenPaper(
        ?int $rvid = null,
        int $status = Episciences_Paper::STATUS_BEING_REVIEWED,
        int $ownerUid = self::OWNER_UID,
        string $identifier = '42',
        int $repoId = 1,
    ): void {
        $rvid ??= RVID;
        $row = [
            'DOCID' => self::DOCID,
            'PAPERID' => self::PAPERID,
            'RVID' => $rvid,
            'VID' => 0,
            'SID' => 0,
            'UID' => $ownerUid,
            'STATUS' => $status,
            'VERSION' => 1,
            'IDENTIFIER' => $identifier,
            'REPOID' => $repoId,
            'DOI' => '',
            'FLAG' => 'submitted',
            'WHEN' => '2026-01-01 00:00:00',
            'SUBMISSION_DATE' => '2026-01-01 00:00:00',
            'MODIFICATION_DATE' => '2026-01-01 00:00:00',
            'PUBLICATION_DATE' => $status === Episciences_Paper::STATUS_PUBLISHED ? '2026-01-02 00:00:00' : null,
            'RECORD' => '<record></record>',
        ];
        $this->installResponders($row);
    }

    private function givenZenodoPaperWithFiles(?int $rvid = null, int $status = Episciences_Paper::STATUS_SUBMITTED): void
    {
        $rvid ??= RVID;
        $this->files = [
            [
                'id' => 1,
                'doc_id' => self::DOCID,
                'source' => (int)Episciences_Repositories::ZENODO_REPO_ID,
                'file_name' => 'old.pdf',
                'checksum' => 'aaa',
                'checksum_type' => 'md5',
                'self_link' => 'https://example.org/old.pdf',
                'file_size' => 100,
                'file_type' => 'application/pdf',
                'is_main' => 1,
            ],
            [
                'id' => 2,
                'doc_id' => self::DOCID,
                'source' => (int)Episciences_Repositories::ZENODO_REPO_ID,
                'file_name' => 'new.pdf',
                'checksum' => 'bbb',
                'checksum_type' => 'md5',
                'self_link' => 'https://example.org/new.pdf',
                'file_size' => 200,
                'file_type' => 'application/pdf',
                'is_main' => 0,
            ],
            [
                'id' => 99,
                'doc_id' => self::DOCID + 1,
                'source' => (int)Episciences_Repositories::ZENODO_REPO_ID,
                'file_name' => 'other.pdf',
                'checksum' => 'ccc',
                'checksum_type' => 'md5',
                'self_link' => 'https://example.org/other.pdf',
                'file_size' => 300,
                'file_type' => 'application/pdf',
                'is_main' => 0,
            ],
        ];
        $row = [
            'DOCID' => self::DOCID,
            'PAPERID' => self::PAPERID,
            'RVID' => $rvid,
            'VID' => 0,
            'SID' => 0,
            'UID' => self::OWNER_UID,
            'STATUS' => $status,
            'VERSION' => 1,
            'IDENTIFIER' => '42',
            'REPOID' => (int)Episciences_Repositories::ZENODO_REPO_ID,
            'DOI' => '',
            'FLAG' => 'submitted',
            'WHEN' => '2026-01-01 00:00:00',
            'SUBMISSION_DATE' => '2026-01-01 00:00:00',
            'MODIFICATION_DATE' => '2026-01-01 00:00:00',
            'PUBLICATION_DATE' => null,
            'RECORD' => '<record></record>',
        ];
        $this->installResponders($row);
    }

    private function givenCopyEditingPaper(int $status = Episciences_Paper::STATUS_CE_REVIEW_FORMATTING_DEPOSED): void
    {
        $this->commentsById = [
            self::PCID => [
                'PCID' => self::PCID,
                'PARENTID' => null,
                'TYPE' => Episciences_CommentsManager::TYPE_REVIEW_FORMATTING_DEPOSED_REQUEST,
                'DOCID' => self::DOCID,
                'UID' => 2222,
                'SCREEN_NAME' => 'Requester',
                'MESSAGE' => 'Please submit final version',
                'FILE' => null,
                'OPTIONS' => null,
                'DEADLINE' => null,
                'WHEN' => '2026-01-01 00:00:00',
            ],
        ];
        $this->givenPaper(status: $status);
    }

    private function givenDataDescriptorPaper(int $status): void
    {
        $row = [
            'DOCID' => self::DOCID,
            'PAPERID' => self::PAPERID,
            'RVID' => RVID,
            'VID' => 0,
            'SID' => 0,
            'UID' => self::OWNER_UID,
            'STATUS' => $status,
            'VERSION' => 1,
            'IDENTIFIER' => '42',
            'REPOID' => (int)Episciences_Repositories::ZENODO_REPO_ID,
            'DOI' => '',
            'FLAG' => 'submitted',
            'TYPE' => json_encode(['title' => Episciences_Paper::DATASET_TYPE_TITLE], JSON_THROW_ON_ERROR),
            'WHEN' => '2026-01-01 00:00:00',
            'SUBMISSION_DATE' => '2026-01-01 00:00:00',
            'MODIFICATION_DATE' => '2026-01-01 00:00:00',
            'PUBLICATION_DATE' => $status === Episciences_Paper::STATUS_PUBLISHED ? '2026-01-02 00:00:00' : null,
            'RECORD' => '<record></record>',
        ];
        $this->installResponders($row);
    }

    private function givenViewPaper(int $status): void
    {
        $row = [
            'DOCID' => self::DOCID,
            'PAPERID' => self::PAPERID,
            'RVID' => RVID,
            'VID' => 0,
            'SID' => 0,
            'UID' => self::OWNER_UID,
            'STATUS' => $status,
            'VERSION' => 1,
            'IDENTIFIER' => '42',
            'REPOID' => 1,
            'DOI' => '',
            'FLAG' => 'submitted',
            'WHEN' => '2026-01-01 00:00:00',
            'SUBMISSION_DATE' => '2026-01-01 00:00:00',
            'MODIFICATION_DATE' => '2026-01-01 00:00:00',
            'PUBLICATION_DATE' => $status === Episciences_Paper::STATUS_PUBLISHED ? '2026-01-02 00:00:00' : null,
            'RECORD' => '<record></record>',
        ];
        $this->installResponders($row);
    }

    /**
     * @param array<string, mixed> $paperRow
     */
    private function installResponders(array $paperRow): void
    {
        Zend_Registry::set('reviewSettings', [Episciences_Review::SETTING_REPOSITORIES => [1, 4]]);
        $this->db->respondTo('/FROM `PAPERS`/', static fn(string $sql): array => str_contains($sql, 'STATUS = ' . Episciences_Paper::STATUS_PUBLISHED) && (int)$paperRow['STATUS'] !== Episciences_Paper::STATUS_PUBLISHED ? [] : [$paperRow]);

        $this->db->respondTo('/FROM `' . preg_quote(T_PAPER_FILES, '/') . '`/', function (string $sql): array {
            if (preg_match('/\bid = (\d+)/', $sql, $match) === 1) {
                $targetId = (int)$match[1];
                return array_values(array_filter($this->files, static fn(array $file): bool => (int)$file['id'] === $targetId));
            }
            $rows = array_values(array_filter($this->files, static fn(array $file): bool => (int)$file['doc_id'] === self::DOCID));
            if (str_contains($sql, 'is_main = 1')) {
                return array_values(array_filter($rows, static fn(array $file): bool => (int)$file['is_main'] === 1));
            }

            return $rows;
        });

        $this->db->respondTo('/FROM `' . preg_quote(T_PAPER_COMMENTS, '/') . '`/', function (string $sql): array {
            if (preg_match('/PCID = (\d+)/', $sql, $match) === 1) {
                $comment = $this->commentsById[(int)$match[1]] ?? null;
                return $comment === null ? [] : [$comment];
            }
            if (preg_match('/TYPE IN \(([\d, ]+)\)/', $sql, $match) === 1) {
                $wantedTypes = array_map('intval', preg_split('/\s*,\s*/', $match[1]) ?: []);
                return array_values(array_filter(
                    $this->commentsById,
                    static fn(array $row): bool => in_array((int)$row['TYPE'], $wantedTypes, true)
                ));
            }

            return array_values($this->commentsById);
        });

        $this->db->respondTo('/FROM `' . preg_quote(T_ASSIGNMENTS, '/') . '`/', function (string $sql): array {
            $rows = [];
            foreach ($this->assignments as $index => $entry) {
                if (preg_match("/ROLEID = '([^']+)'/", $sql, $roleMatch) === 1 && $roleMatch[1] !== $entry['role']) {
                    continue;
                }
                $rows[] = [
                    'UID' => $entry['uid'],
                    'ID' => $index + 1,
                    'RVID' => RVID,
                    'ITEMID' => self::DOCID,
                    'ITEM' => 'paper',
                    'TMP_USER' => 0,
                    'ROLEID' => $entry['role'],
                    'STATUS' => $entry['status'],
                    'WHEN' => '2026-01-01 00:00:00',
                    'DEADLINE' => null,
                ];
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
                    'paper_id' => self::PAPERID,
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

    private function assertPaperQueriesScopedToCurrentJournal(): void
    {
        $paperQueries = array_filter(
            $this->db->selects(),
            static fn(string $sql): bool => str_contains($sql, 'FROM `PAPERS`')
                && !str_starts_with(trim($sql), 'SELECT `PAPERS`.`DOCID`')
        );
        self::assertNotEmpty($paperQueries);
        foreach ($paperQueries as $sql) {
            self::assertMatchesRegularExpression('/`?RVID`?\s*=\s*' . RVID . '\b/', $sql);
        }
    }

    private function assertNothingWritten(): void
    {
        self::assertSame([], $this->db->inserts());
        self::assertSame([], $this->db->updates());
        self::assertSame([], $this->db->deletes());
    }

    private static function seedMapperCache(): void
    {
        $accounts = [];
        foreach ([self::UID, self::OWNER_UID, self::EDITOR_UID, self::REVIEWER_UID] as $uid) {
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
        $property = new ReflectionProperty(Ccsd_User_Models_UserMapper::class, '_cache');
        $property->setValue(null, $accounts);
    }

    private static function clearMapperCache(): void
    {
        $property = new ReflectionProperty(Ccsd_User_Models_UserMapper::class, '_cache');
        $property->setValue(null, []);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private static function defaultMetadataSources(): array
    {
        return [
            (int)Episciences_Repositories::HAL_REPO_ID => [
                'id' => Episciences_Repositories::HAL_REPO_ID,
                'name' => 'HAL',
                'type' => 'repository',
                'status' => '1',
                'identifier' => 'oai:HAL:%%IDv%%VERSION',
                'base_url' => 'https://api.archives-ouvertes.fr/oai/hal/',
                'doi_prefix' => '',
                'api_url' => 'https://api.archives-ouvertes.fr',
                'doc_url' => 'https://hal.science/%%IDv%%VERSION',
                'paper_url' => 'https://hal.science/%%IDv%%VERSION/document',
            ],
            (int)Episciences_Repositories::ZENODO_REPO_ID => [
                'id' => Episciences_Repositories::ZENODO_REPO_ID,
                'name' => 'Zenodo',
                'type' => 'repository',
                'status' => '1',
                'identifier' => 'oai:zenodo.org:%%ID',
                'base_url' => null,
                'doi_prefix' => '10.5281',
                'api_url' => 'https://zenodo.org/api/',
                'doc_url' => 'https://zenodo.org/record/%%ID',
                'paper_url' => '',
            ],
        ];
    }

    private static function resetRepositoriesCache(): void
    {
        $property = new ReflectionProperty(Episciences_Repositories::class, '_repositories');
        $property->setValue(null, []);
    }
}

final class ReplyProbePaperController extends PaperController
{
    public function probeSaveReply(int $id, Episciences_Paper $paper): bool
    {
        return $this->saveReply($id, $paper);
    }
}
