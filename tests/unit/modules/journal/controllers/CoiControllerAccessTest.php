<?php

declare(strict_types=1);

namespace unit\modules\journal\controllers;

use Ccsd_Db_Adapter_Cas;
use Ccsd_User_Models_UserMapper;
use Ccsd_View_Helper_Message;
use CoiController;
use Episciences\Paper\CoiManagementRefusal;
use Episciences\Security\AccessLog;
use Episciences_Acl;
use Episciences_Paper;
use Episciences_Paper_Conflict;
use Episciences_Paper_Logger;
use Episciences_Review;
use Episciences_User_Assignment;
use Episciences_User_AssignmentsManager;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionProperty;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use unit\library\Episciences\Security\SecurityLogCaptureTrait;
use unit\modules\ControllerTestCase;
use unit\modules\support\RecordingDbAdapter;
use Zend_Controller_Action_HelperBroker;
use Zend_Controller_Front;
use Zend_Db_Adapter_Abstract;
use Zend_Locale;
use Zend_Registry;

require_once dirname(__DIR__, 3) . '/library/Episciences/Security/SecurityLogCaptureTrait.php';

/**
 * Access and input checks for CoiController::deleteAction() and CoiController::reportAction().
 */
final class CoiControllerAccessTest extends ControllerTestCase
{
    use SecurityLogCaptureTrait;

    private const int DOCID = 12;
    private const int PAPERID = 12;
    private const int OTHER_PAPERID = 99;
    private const int CONFLICT_ID = 7;
    private const int OTHER_RVID = 9999;
    private const int AUTHOR_UID = 99;
    private const int CO_AUTHOR_UID = 14;
    private const int SECRETARY_UID = 4242;

    private mixed $previousLocale = null;

    /** @var array<string, mixed>|null */
    private ?array $previousReviewSettings = null;

    private ?Zend_Db_Adapter_Abstract $previousCasAdapter = null;

    /** @var array<int|string, string> */
    private array $previousScriptPaths = [];

    /** @var array<string, string> */
    private array $journalSettings = [Episciences_Review::SETTING_SYSTEM_IS_COI_ENABLED => '1'];

    private ?int $paperRvid = RVID;

    private int $paperStatus = Episciences_Paper::STATUS_BEING_REVIEWED;

    private int $paperOwnerUid = self::AUTHOR_UID;

    private ?int $conflictPaperId = self::PAPERID;

    private string $loggedConflictAnswer = Episciences_Paper_Conflict::AVAILABLE_ANSWER['no'];

    private bool $withCoAuthor = false;

    /** Not computed from the record on the command line */
    private string $paperXml = '';

    #[\Override]
    public static function setUpBeforeClass(): void
    {
        self::loadController('journal', 'CoiController');
    }

    #[\Override]
    protected function setUp(): void
    {
        $registry = Zend_Registry::getInstance();
        $this->previousLocale = $registry->isRegistered('Zend_Locale') ? $registry->get('Zend_Locale') : null;
        $registry->set('Zend_Locale', new Zend_Locale('en_US'));
        $this->previousReviewSettings = $registry->isRegistered('reviewSettings') ? $registry->get('reviewSettings') : null;
        $registry->set('reviewSettings', $this->journalSettings);

        $view = Zend_Controller_Action_HelperBroker::getStaticHelper('viewRenderer')->view;
        if ($view !== null) {
            $view->clearVars();
            $this->previousScriptPaths = $view->getScriptPaths();
            $view->addScriptPath(APPLICATION_PATH . '/modules/common/views/scripts/');
        }

        Episciences_User_AssignmentsManager::setCachePool(new ArrayAdapter(0, false));
        $this->ensureDefaultRoutes();
        $this->clearFlashMessages();
        $this->registerDynamicFixtures();
        $this->setUpAccountFixtures();
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->clearFlashMessages();
        $view = Zend_Controller_Action_HelperBroker::getStaticHelper('viewRenderer')->view;
        if ($view !== null) {
            $view->setScriptPath($this->previousScriptPaths);
        }
        Episciences_User_AssignmentsManager::setCachePool(new ArrayAdapter(0, false));
        self::accountCache([]);
        (new ReflectionProperty(Ccsd_Db_Adapter_Cas::class, 'cas_adapter'))->setValue(null, $this->previousCasAdapter);
        if ($this->previousLocale !== null) {
            Zend_Registry::set('Zend_Locale', $this->previousLocale);
        } else {
            Zend_Registry::getInstance()->offsetUnset('Zend_Locale');
        }
        if ($this->previousReviewSettings === null) {
            Zend_Registry::getInstance()->offsetUnset('reviewSettings');
        } else {
            Zend_Registry::set('reviewSettings', $this->previousReviewSettings);
        }
    }

    // ------------------------------------------------------------------
    // deleteAction
    // ------------------------------------------------------------------

    public function testDeleteRejectsNonXhrRequestWithNotFoundPage(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);

        $result = $this->dispatch(
            CoiController::class,
            'delete',
            $this->postRequest(['conflictId' => (string)self::CONFLICT_ID, 'docId' => (string)self::DOCID], true)
        );

        self::assertSame(404, $result->statusCode());
        $this->assertNothingWritten();
    }

    public function testDeleteRejectsNonPostXhrRequestWithMethodNotAllowed(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);

        $request = $this->getRequest(['conflictId' => (string)self::CONFLICT_ID, 'docId' => (string)self::DOCID]);
        $request->setHeader('X-Requested-With', 'XMLHttpRequest');
        $result = $this->dispatch(CoiController::class, 'delete', $request);

        self::assertSame(405, $result->statusCode());
        $json = $result->json();
        self::assertIsArray($json);
        self::assertArrayHasKey('message', $json);
        $this->assertNothingWritten();
    }

    public function testDeleteRefusesNonSecretaryWithForbiddenAndAccessLog(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_EDITOR]);

        $result = $this->dispatch(
            CoiController::class,
            'delete',
            $this->xhrPostRequest(['conflictId' => (string)self::CONFLICT_ID, 'docId' => (string)self::DOCID], true)
        );

        self::assertSame(403, $result->statusCode());
        $json = $result->json();
        self::assertIsArray($json);
        self::assertSame("Vous n'avez pas les droits suffisants pour effectuer cette action.", $json['message'] ?? null);
        self::assertSame(
            [[AccessLog::HTTP_FORBIDDEN, CoiManagementRefusal::NOT_SECRETARY->value]],
            $this->loggedEvents('reason')
        );
        $this->assertNothingWritten();
    }

    /**
     * @return iterable<string, array{mixed, mixed}>
     */
    public static function malformedDeleteIdentifiers(): iterable
    {
        yield 'omitted conflictId' => [null, (string)self::DOCID];
        yield 'empty conflictId' => ['', (string)self::DOCID];
        yield 'zero conflictId' => ['0', (string)self::DOCID];
        yield 'negative conflictId' => ['-1', (string)self::DOCID];
        yield 'text conflictId' => ['abc', (string)self::DOCID];
        yield 'array conflictId' => [['7'], (string)self::DOCID];
        yield 'omitted docId' => [(string)self::CONFLICT_ID, null];
        yield 'empty docId' => [(string)self::CONFLICT_ID, ''];
        yield 'zero docId' => [(string)self::CONFLICT_ID, '0'];
        yield 'negative docId' => [(string)self::CONFLICT_ID, '-2'];
        yield 'text docId' => [(string)self::CONFLICT_ID, 'abc'];
        yield 'array docId' => [(string)self::CONFLICT_ID, ['12']];
    }

    #[DataProvider('malformedDeleteIdentifiers')]
    public function testDeleteRejectsMalformedIdentifiersWithBadRequest(mixed $conflictId, mixed $docId): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);

        $post = [];
        if ($conflictId !== null) {
            $post['conflictId'] = $conflictId;
        }
        if ($docId !== null) {
            $post['docId'] = $docId;
        }

        $result = $this->dispatch(
            CoiController::class,
            'delete',
            $this->xhrPostRequest($post, true)
        );

        self::assertSame(400, $result->statusCode());
        $json = $result->json();
        self::assertIsArray($json);
        self::assertArrayHasKey('message', $json);
        self::assertSame([], $this->db->selects());
        $this->assertNothingWritten();
    }

    public function testDeleteMasksUnknownAndOtherJournalPaperAsNotFound(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $this->paperRvid = null;

        $unknown = $this->dispatch(
            CoiController::class,
            'delete',
            $this->xhrPostRequest(['conflictId' => (string)self::CONFLICT_ID, 'docId' => (string)self::DOCID], true)
        );
        $unknownJson = $unknown->json();

        $this->paperRvid = self::OTHER_RVID;
        $otherJournal = $this->dispatch(
            CoiController::class,
            'delete',
            $this->xhrPostRequest(['conflictId' => (string)self::CONFLICT_ID, 'docId' => (string)self::DOCID], true)
        );

        self::assertSame(404, $unknown->statusCode());
        self::assertSame(404, $otherJournal->statusCode());
        self::assertSame($unknownJson, $otherJournal->json());
        self::assertSame(
            [
                [AccessLog::NOT_FOUND_MASKED, 'paper_not_in_journal', self::DOCID],
                [AccessLog::NOT_FOUND_MASKED, 'paper_not_in_journal', self::DOCID],
            ],
            $this->loggedEvents('reason', 'docid')
        );
        foreach ($this->paperQueries() as $sql) {
            self::assertMatchesRegularExpression('/\bRVID = ' . RVID . '\b/', $sql);
        }
        $this->assertNothingWritten();
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function deletedOrRemovedStatuses(): iterable
    {
        yield 'deleted' => [Episciences_Paper::STATUS_DELETED];
        yield 'removed' => [Episciences_Paper::STATUS_REMOVED];
    }

    #[DataProvider('deletedOrRemovedStatuses')]
    public function testDeleteRefusesDeletedOrRemovedPaper(int $status): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $this->paperStatus = $status;

        $result = $this->dispatch(
            CoiController::class,
            'delete',
            $this->xhrPostRequest(['conflictId' => (string)self::CONFLICT_ID, 'docId' => (string)self::DOCID], true)
        );

        self::assertSame(403, $result->statusCode());
        $json = $result->json();
        self::assertIsArray($json);
        $expectedMessage = $status === Episciences_Paper::STATUS_DELETED
            ? 'Le document demandé a été supprimé par son auteur.'
            : 'Le document demandé a été supprimé par la revue.';
        self::assertSame($expectedMessage, $json['message'] ?? null);
        self::assertSame(
            [[AccessLog::HTTP_FORBIDDEN, CoiManagementRefusal::DELETED_OR_REMOVED->value, self::DOCID]],
            $this->loggedEvents('reason', 'docid')
        );
        $this->assertNothingWritten();
    }

    public function testDeleteRefusesSecretaryWhoIsContributorOrCoAuthor(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY], self::AUTHOR_UID);
        $contributor = $this->dispatch(
            CoiController::class,
            'delete',
            $this->xhrPostRequest(['conflictId' => (string)self::CONFLICT_ID, 'docId' => (string)self::DOCID], true)
        );
        self::assertSame(403, $contributor->statusCode());
        $contributorJson = $contributor->json();
        self::assertIsArray($contributorJson);
        self::assertSame('Vous ne pouvez pas modifier un article que vous avez vous-même déposé.', $contributorJson['message'] ?? null);

        $this->logInAs([Episciences_Acl::ROLE_SECRETARY], self::CO_AUTHOR_UID);
        $this->withCoAuthor = true;
        $coAuthor = $this->dispatch(
            CoiController::class,
            'delete',
            $this->xhrPostRequest(['conflictId' => (string)self::CONFLICT_ID, 'docId' => (string)self::DOCID], true)
        );
        self::assertSame(403, $coAuthor->statusCode());
        $coAuthorJson = $coAuthor->json();
        self::assertIsArray($coAuthorJson);
        self::assertSame('Vous ne pouvez pas modifier un article que vous avez vous-même déposé.', $coAuthorJson['message'] ?? null);

        // Co-author switched to another secretary account (su)
        $this->logInAs([Episciences_Acl::ROLE_CHIEF_EDITOR], self::CO_AUTHOR_UID);
        $this->impersonate([Episciences_Acl::ROLE_SECRETARY], self::SECRETARY_UID);
        $switchedCoAuthor = $this->dispatch(
            CoiController::class,
            'delete',
            $this->xhrPostRequest(['conflictId' => (string)self::CONFLICT_ID, 'docId' => (string)self::DOCID], true)
        );
        self::assertSame(403, $switchedCoAuthor->statusCode());

        self::assertSame(
            [
                [AccessLog::HTTP_FORBIDDEN, CoiManagementRefusal::OWN_SUBMISSION->value, self::DOCID],
                [AccessLog::HTTP_FORBIDDEN, CoiManagementRefusal::OWN_SUBMISSION->value, self::DOCID],
                [AccessLog::HTTP_FORBIDDEN, CoiManagementRefusal::OWN_SUBMISSION->value, self::DOCID],
            ],
            $this->loggedEvents('reason', 'docid')
        );
        $this->assertNothingWritten();
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function blockingConflictAnswers(): iterable
    {
        yield 'declared yes' => [Episciences_Paper_Conflict::AVAILABLE_ANSWER['yes']];
        yield 'unanswered later' => [Episciences_Paper_Conflict::AVAILABLE_ANSWER['later']];
    }

    #[DataProvider('blockingConflictAnswers')]
    public function testDeleteRefusesSecretaryWithConflictOnPaper(string $answer): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $this->loggedConflictAnswer = $answer;

        $result = $this->dispatch(
            CoiController::class,
            'delete',
            $this->xhrPostRequest(['conflictId' => (string)self::CONFLICT_ID, 'docId' => (string)self::DOCID], true)
        );

        self::assertSame(403, $result->statusCode());
        $json = $result->json();
        self::assertIsArray($json);
        self::assertSame(
            "Vous ne pouvez pas modifier cet article, car vous avez déclaré un conflit d'intérêts avec cette soumission.",
            $json['message'] ?? null
        );
        self::assertSame(
            [[AccessLog::HTTP_FORBIDDEN, CoiManagementRefusal::CONFLICT_OF_INTEREST->value, self::DOCID]],
            $this->loggedEvents('reason', 'docid')
        );
        $this->assertNothingWritten();
    }

    /**
     * @return iterable<string, array{?int}>
     */
    public static function missingOrForeignConflictIds(): iterable
    {
        yield 'missing conflict' => [null];
        yield 'conflict of another paper' => [self::OTHER_PAPERID];
    }

    #[DataProvider('missingOrForeignConflictIds')]
    public function testDeleteMasksMissingOrOtherPaperConflictAsNotFound(?int $conflictPaperId): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $this->conflictPaperId = $conflictPaperId;

        $result = $this->dispatch(
            CoiController::class,
            'delete',
            $this->xhrPostRequest(['conflictId' => (string)self::CONFLICT_ID, 'docId' => (string)self::DOCID], true)
        );

        self::assertSame(404, $result->statusCode());
        $json = $result->json();
        self::assertIsArray($json);
        self::assertArrayHasKey('message', $json);
        self::assertSame(
            [[AccessLog::NOT_FOUND_MASKED, 'conflict_not_in_paper', self::DOCID, self::CONFLICT_ID]],
            $this->loggedEvents('reason', 'docid', 'cid')
        );
        $this->assertNothingWritten();
    }

    public function testDeleteSucceedsForEligibleSecretaryAndLogsRevertedEvent(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);

        $result = $this->dispatch(
            CoiController::class,
            'delete',
            $this->xhrPostRequest(['conflictId' => (string)self::CONFLICT_ID, 'docId' => (string)self::DOCID], true)
        );

        self::assertSame(200, $result->statusCode());
        self::assertSame('1', $result->output);
        self::assertSame([], $this->loggedEvents());
        self::assertCount(1, $this->db->deletes());
        $logs = array_values(array_filter(
            $this->db->inserts(),
            static fn(array $insert): bool => $insert['table'] === T_LOGS
        ));
        self::assertCount(1, $logs);
        self::assertSame(Episciences_Paper_Logger::CODE_COI_REVERTED, $logs[0]['values']['ACTION']);
    }

    // ------------------------------------------------------------------
    // reportAction and conflictProcessing
    // ------------------------------------------------------------------

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function malformedReportIds(): iterable
    {
        yield 'zero' => ['0'];
        yield 'negative' => ['-1'];
        yield 'text' => ['abc'];
        yield 'array' => [['12']];
    }

    #[DataProvider('malformedReportIds')]
    public function testReportRejectsMalformedIdWithMaskedNotFound(mixed $rawId): void
    {
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_EDITOR]);

        $result = $this->dispatch(
            CoiController::class,
            'report',
            $this->getRequest([], ['id' => $rawId])
        );

        self::assertSame(404, $result->statusCode());
        self::assertSame(
            [[AccessLog::NOT_FOUND_MASKED, 'paper_not_in_journal', null]],
            $this->loggedEvents('reason', 'docid')
        );
        $this->assertNothingWritten();
    }

    public function testReportMasksUnknownAndOtherJournalPaperAsNotFound(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_EDITOR]);
        $this->paperRvid = null;

        $unknown = $this->dispatch(
            CoiController::class,
            'report',
            $this->getRequest([], ['id' => (string)self::DOCID])
        );

        $this->paperRvid = self::OTHER_RVID;
        $otherJournal = $this->dispatch(
            CoiController::class,
            'report',
            $this->getRequest([], ['id' => (string)self::DOCID])
        );

        self::assertSame(404, $unknown->statusCode());
        self::assertSame(404, $otherJournal->statusCode());
        self::assertSame(
            [
                [AccessLog::NOT_FOUND_MASKED, 'paper_not_in_journal', self::DOCID],
                [AccessLog::NOT_FOUND_MASKED, 'paper_not_in_journal', self::DOCID],
            ],
            $this->loggedEvents('reason', 'docid')
        );
        foreach ($this->paperQueries() as $sql) {
            self::assertMatchesRegularExpression('/\bRVID = ' . RVID . '\b/', $sql);
        }
        $this->assertNothingWritten();
    }

    #[DataProvider('deletedOrRemovedStatuses')]
    public function testReportRefusesDeletedOrRemovedPaperOnGetAndPost(int $status): void
    {
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_EDITOR]);
        $this->paperStatus = $status;
        $this->loggedConflictAnswer = Episciences_Paper_Conflict::AVAILABLE_ANSWER['later'];

        $get = $this->dispatch(
            CoiController::class,
            'report',
            $this->getRequest([], ['id' => (string)self::DOCID])
        );
        self::assertSame('/administratepaper/assigned', $get->redirectUrl());
        $expectedFlash = $status === Episciences_Paper::STATUS_DELETED
            ? 'Le document demandé a été supprimé par son auteur.'
            : 'Le document demandé a été supprimé par la revue.';
        $flash = Zend_Controller_Action_HelperBroker::getStaticHelper('FlashMessenger');
        self::assertSame([$expectedFlash], $flash->setNamespace(Ccsd_View_Helper_Message::MSG_ERROR)->getCurrentMessages());
        $this->clearFlashMessages();

        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $post = $this->dispatch(
            CoiController::class,
            'report',
            $this->postRequest([
                'id' => (string)self::DOCID,
                'coiReport' => Episciences_Paper_Conflict::AVAILABLE_ANSWER['no'],
                'message' => 'Note',
            ], true)
        );
        self::assertSame('/administratepaper/list', $post->redirectUrl());
        self::assertSame([$expectedFlash], $flash->setNamespace(Ccsd_View_Helper_Message::MSG_ERROR)->getCurrentMessages());
        self::assertSame(
            [
                [AccessLog::ACCESS_REDIRECTED, CoiManagementRefusal::DELETED_OR_REMOVED->value, self::DOCID],
                [AccessLog::ACCESS_REDIRECTED, CoiManagementRefusal::DELETED_OR_REMOVED->value, self::DOCID],
            ],
            $this->loggedEvents('reason', 'docid')
        );
        $this->assertNothingWritten();
    }

    public function testReportRedirectsContributorAndCoAuthorWithoutRecordingConflict(): void
    {
        $this->loggedConflictAnswer = Episciences_Paper_Conflict::AVAILABLE_ANSWER['later'];

        $this->logInAs([Episciences_Acl::ROLE_SECRETARY], self::AUTHOR_UID);
        $contributor = $this->dispatch(
            CoiController::class,
            'report',
            $this->postRequest([
                'id' => (string)self::DOCID,
                'coiReport' => Episciences_Paper_Conflict::AVAILABLE_ANSWER['no'],
                'message' => 'Note',
            ], true)
        );
        self::assertSame('/paper/view?id=' . self::DOCID, $contributor->redirectUrl());

        $this->logInAs([Episciences_Acl::ROLE_SECRETARY], self::CO_AUTHOR_UID);
        $this->withCoAuthor = true;
        $coAuthor = $this->dispatch(
            CoiController::class,
            'report',
            $this->getRequest([], ['id' => (string)self::DOCID])
        );
        self::assertSame('/paper/view?id=' . self::DOCID, $coAuthor->redirectUrl());
        self::assertSame(
            [
                [AccessLog::ACCESS_REDIRECTED, CoiManagementRefusal::OWN_SUBMISSION->value, self::DOCID],
                [AccessLog::ACCESS_REDIRECTED, CoiManagementRefusal::OWN_SUBMISSION->value, self::DOCID],
            ],
            $this->loggedEvents('reason', 'docid')
        );
        $this->assertNothingWritten();
    }

    public function testReportRedirectsToPaperManagementWhenCoiDisabled(): void
    {
        $this->applyJournalSettings([Episciences_Review::SETTING_SYSTEM_IS_COI_ENABLED => '0']);
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_EDITOR]);

        $result = $this->dispatch(
            CoiController::class,
            'report',
            $this->getRequest([], ['id' => (string)self::DOCID])
        );

        self::assertSame('/administratepaper/view?id=' . self::DOCID, $result->redirectUrl());
        self::assertNull($result->view?->metadata);
        $this->assertNothingWritten();
    }

    public function testReportRejectsUnexpectedAnswerAndPreservesSessionToken(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_EDITOR]);
        $this->loggedConflictAnswer = Episciences_Paper_Conflict::AVAILABLE_ANSWER['later'];
        $validToken = $this->requestToken();

        $request = $this->postRequest([
            'id' => (string)self::DOCID,
            'coiReport' => 'invalid-answer',
            'message' => 'Note',
            'csrf_token' => 'stale-body-token',
        ]);
        $request->setHeader('X-CSRF-Token', $validToken);

        $result = $this->dispatch(CoiController::class, 'report', $request);

        self::assertNull($result->redirectUrl());
        self::assertSame($validToken, $result->view?->form->getElement('csrf_token')?->getValue());
        $this->assertNothingWritten();
    }

    public function testReportDisplaysFormAndMetadataOnGetWhenAnswerPending(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_EDITOR]);
        $this->loggedConflictAnswer = Episciences_Paper_Conflict::AVAILABLE_ANSWER['later'];

        $result = $this->dispatch(
            CoiController::class,
            'report',
            $this->getRequest([], ['id' => (string)self::DOCID])
        );

        self::assertSame(200, $result->statusCode());
        self::assertNull($result->redirectUrl());
        self::assertInstanceOf(Episciences_Paper::class, $result->view?->paper);
        self::assertNotNull($result->view->form);
        self::assertIsArray($result->view->metadata);
    }

    public function testReportPageKeepsASingleMainHeading(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_EDITOR]);
        $this->loggedConflictAnswer = Episciences_Paper_Conflict::AVAILABLE_ANSWER['later'];
        $this->paperXml = '<record><metadata>'
            . '<oai_dc:dc xmlns:oai_dc="http://www.openarchives.org/OAI/2.0/oai_dc/" xmlns:dc="http://purl.org/dc/elements/1.1/">'
            . '<dc:title>Paper title</dc:title></oai_dc:dc></metadata></record>';

        $result = $this->dispatch(CoiController::class, 'report', $this->getRequest([], ['id' => (string)self::DOCID]));

        // the main heading of the page is in its view
        $details = (string)$result->view?->paper->getXslt();
        self::assertStringContainsString('<h2 class="panel-title"', $details);
        self::assertStringNotContainsString('<h1', $details);
    }

    public function testReportRejectsNonStringMessageViaFormValidation(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_EDITOR]);
        $this->loggedConflictAnswer = Episciences_Paper_Conflict::AVAILABLE_ANSWER['later'];

        $result = $this->dispatch(
            CoiController::class,
            'report',
            $this->postRequest([
                'id' => (string)self::DOCID,
                'coiReport' => Episciences_Paper_Conflict::AVAILABLE_ANSWER['no'],
                'message' => ['nested'],
            ], true)
        );

        self::assertNull($result->redirectUrl());
        $this->assertNothingWritten();
    }

    public function testReportRecordsNoConflictAndRedirectsToPaperManagement(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_EDITOR]);
        $this->loggedConflictAnswer = Episciences_Paper_Conflict::AVAILABLE_ANSWER['later'];

        $result = $this->dispatch(
            CoiController::class,
            'report',
            $this->postRequest([
                'id' => (string)self::DOCID,
                'coiReport' => Episciences_Paper_Conflict::AVAILABLE_ANSWER['no'],
                'message' => 'No conflict',
            ], true)
        );

        self::assertSame('/administratepaper/view?id=' . self::DOCID, $result->redirectUrl());
        $conflicts = array_values(array_filter(
            $this->db->inserts(),
            static fn(array $insert): bool => $insert['table'] === T_PAPER_CONFLICTS
        ));
        self::assertCount(1, $conflicts);
        self::assertSame('No conflict', $conflicts[0]['values']['message']);
        self::assertSame(Episciences_Paper_Conflict::AVAILABLE_ANSWER['no'], $conflicts[0]['values']['answer']);
    }

    // ------------------------------------------------------------------
    // Fixtures & helpers
    // ------------------------------------------------------------------

    /**
     * @param array<string, string> $settings
     */
    private function applyJournalSettings(array $settings): void
    {
        $this->journalSettings = $settings;
        Zend_Registry::set('reviewSettings', $settings);
        $property = new ReflectionProperty(\Episciences_ReviewsManager::class, '_cache');
        $property->setValue(null, []);
    }

    private function registerDynamicFixtures(): void
    {
        $this->db->respondTo('/FROM `REVIEW` WHERE \\(RVID = ' . RVID . '\\)/', [['RVID' => RVID, 'CODE' => 'unittests', 'NAME' => 'Unit tests', 'STATUS' => 1]]);
        $this->db->respondTo('/FROM `REVIEW_SETTING` WHERE \\(RVID = ' . RVID . '\\)/', fn(): array => array_map(
            static fn(string $setting, string $value): array => ['RVID' => RVID, 'SETTING' => $setting, 'VALUE' => $value],
            array_keys($this->journalSettings),
            array_values($this->journalSettings)
        ));
        $this->db->respondTo('/FROM `REVIEW` WHERE \(CODE = /', [['RVID' => RVID, 'CODE' => 'unittests', 'NAME' => 'Unit tests', 'STATUS' => 1]]);

        $this->db->respondTo('/FROM `PAPERS`/', function (string $sql): array {
            if ($this->paperRvid === null) {
                return [];
            }
            $row = [
                'DOCID' => self::DOCID,
                'PAPERID' => self::PAPERID,
                'RVID' => $this->paperRvid,
                'VID' => 0,
                'SID' => 0,
                'UID' => $this->paperOwnerUid,
                'STATUS' => $this->paperStatus,
                'VERSION' => 1,
                'IDENTIFIER' => '1234',
                'REPOID' => 1,
                'FLAG' => 'submitted',
                'WHEN' => '2026-01-01 00:00:00',
                'SUBMISSION_DATE' => '2026-01-01 00:00:00',
                'MODIFICATION_DATE' => '2026-01-01 00:00:00',
                'XML' => $this->paperXml,
                'RECORD' => '<record><metadata><oai_dc:dc xmlns:oai_dc="http://www.openarchives.org/OAI/2.0/oai_dc/" xmlns:dc="http://purl.org/dc/elements/1.1/">'
                    . '<dc:title>Paper title</dc:title><dc:creator>Lovelace, Ada</dc:creator></oai_dc:dc></metadata></record>',
            ];
            $scopedRvid = preg_match('/\bRVID = (\d+)/', $sql, $matches) === 1 ? (int)$matches[1] : null;

            return $scopedRvid === null || $scopedRvid === $this->paperRvid ? [$row] : [];
        });

        $this->db->respondTo('/FROM `' . preg_quote(T_PAPER_CONFLICTS, '/') . '`/', function (string $sql): array {
            if (str_contains($sql, 'cid = ')) {
                if ($this->conflictPaperId === null) {
                    return [];
                }

                return [[
                    'cid' => self::CONFLICT_ID,
                    'paper_id' => $this->conflictPaperId,
                    'by' => self::AUTHOR_UID,
                    'answer' => Episciences_Paper_Conflict::AVAILABLE_ANSWER['yes'],
                    'message' => 'Conflict note',
                    'date' => '2026-01-01 00:00:00',
                ]];
            }
            if ($this->loggedConflictAnswer === Episciences_Paper_Conflict::AVAILABLE_ANSWER['later']) {
                return [];
            }

            return [[
                'cid' => 1,
                'paper_id' => self::PAPERID,
                'by' => self::SECRETARY_UID,
                'answer' => $this->loggedConflictAnswer,
                'message' => null,
                'date' => '2026-01-02 00:00:00',
                'SCREEN_NAME' => 'Ada Lovelace',
            ]];
        });

        $this->db->respondTo('/FROM `' . preg_quote(T_ASSIGNMENTS, '/') . '`/', function (string $sql): array {
            if ($this->withCoAuthor && str_contains($sql, "ROLEID = '" . Episciences_Acl::ROLE_CO_AUTHOR . "'")) {
                if (preg_match('/\bUID = (\d+)/', $sql, $m) === 1 && (int)$m[1] !== self::CO_AUTHOR_UID) {
                    return [];
                }

                return [[
                    'ID' => 21,
                    'ITEMID' => self::DOCID,
                    'ITEM' => Episciences_User_Assignment::ITEM_PAPER,
                    'UID' => self::CO_AUTHOR_UID,
                    'TMP_USER' => 0,
                    'ROLEID' => Episciences_Acl::ROLE_CO_AUTHOR,
                    'STATUS' => Episciences_User_Assignment::STATUS_ACTIVE,
                    'RVID' => RVID,
                    'WHEN' => '2026-01-01 00:00:00',
                    'DEADLINE' => null,
                ]];
            }

            return [];
        });
    }

    private function setUpAccountFixtures(): void
    {
        $casDb = new RecordingDbAdapter();
        $casDb->respondTo('/^DESCRIBE `T_UTILISATEURS`/', array_map(
            static fn(string $column): array => ['Field' => $column, 'Type' => 'varchar(255)', 'Null' => 'YES', 'Key' => $column === 'UID' ? 'PRI' : '', 'Default' => null, 'Extra' => ''],
            ['UID', 'USERNAME', 'EMAIL', 'CIV', 'FIRSTNAME', 'MIDDLENAME', 'LASTNAME', 'TIME_REGISTERED', 'TIME_MODIFIED', 'VALID']
        ));
        $property = new ReflectionProperty(Ccsd_Db_Adapter_Cas::class, 'cas_adapter');
        $previous = $property->getValue();
        $this->previousCasAdapter = $previous instanceof Zend_Db_Adapter_Abstract ? $previous : null;
        $property->setValue(null, $casDb);
        self::accountCache([
            self::SECRETARY_UID => [
                'UID' => self::SECRETARY_UID,
                'USERNAME' => 'secretary',
                'EMAIL' => 'secretary@example.org',
                'CIV' => '',
                'FIRSTNAME' => 'Ada',
                'MIDDLENAME' => '',
                'LASTNAME' => 'Lovelace',
                'TIME_REGISTERED' => '2026-01-01 00:00:00',
                'TIME_MODIFIED' => '2026-01-01 00:00:00',
                'VALID' => 1,
            ],
            self::CO_AUTHOR_UID => [
                'UID' => self::CO_AUTHOR_UID,
                'USERNAME' => 'coauthor',
                'EMAIL' => 'coauthor@example.org',
                'CIV' => '',
                'FIRSTNAME' => 'Ada',
                'MIDDLENAME' => '',
                'LASTNAME' => 'Lovelace',
                'TIME_REGISTERED' => '2026-01-01 00:00:00',
                'TIME_MODIFIED' => '2026-01-01 00:00:00',
                'VALID' => 1,
            ],
        ]);
    }

    /**
     * @param array<int, array<string, mixed>> $accounts
     */
    private static function accountCache(array $accounts): void
    {
        (new ReflectionProperty(Ccsd_User_Models_UserMapper::class, '_cache'))->setValue(null, $accounts);
    }

    /**
     * @return list<string>
     */
    private function paperQueries(): array
    {
        return array_values(array_filter(
            $this->db->selects(),
            static fn(string $sql): bool => str_contains($sql, 'FROM `PAPERS`')
        ));
    }

    private function assertNothingWritten(): void
    {
        self::assertSame([], $this->db->updates());
        self::assertSame([], $this->db->inserts());
        self::assertSame([], $this->db->deletes());
    }

    private function clearFlashMessages(): void
    {
        $flash = Zend_Controller_Action_HelperBroker::getStaticHelper('FlashMessenger');
        foreach ([Ccsd_View_Helper_Message::MSG_ERROR, Ccsd_View_Helper_Message::MSG_WARNING, 'success'] as $namespace) {
            $flash->setNamespace($namespace)->clearCurrentMessages();
            $flash->setNamespace($namespace)->clearMessages();
        }
    }

    private function ensureDefaultRoutes(): void
    {
        $router = Zend_Controller_Front::getInstance()->getRouter();
        if (!$router->hasRoute('default')) {
            $router->addDefaultRoutes();
        }
    }
}
