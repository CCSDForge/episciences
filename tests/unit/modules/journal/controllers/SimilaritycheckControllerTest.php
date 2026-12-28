<?php

declare(strict_types=1);

namespace unit\modules\journal\controllers;

use Episciences\Security\AccessLog;
use Episciences\Tca\Config\JournalSettings;
use Episciences\Tca\Http\RetryPolicy;
use Episciences\Tca\Messenger\Message\CheckSimilarityMessage;
use Episciences\Tca\Report\JournalFilesReportStorage;
use Episciences\Tca\Repository\SubmissionRepository;
use Episciences\Tca\Repository\SubmissionState;
use Episciences\Tca\TcaServices;
use Episciences\Tca\Ui\PaperSimilarity;
use Episciences_Acl;
use Episciences_Paper;
use Episciences_PapersManager;
use Episciences_User_AssignmentsManager;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use unit\library\Episciences\Messenger\Enqueue\SpyMessageBus;
use unit\library\Episciences\Security\SecurityLogCaptureTrait;
use unit\library\Episciences\Tca\Repository\ChecksInState;
use unit\library\Episciences\Tca\Repository\TcaTestDatabase;
use unit\library\Episciences\Tca\TcaTestTrait;
use unit\modules\ControllerTestCase;
use unit\modules\support\DispatchResult;
use unit\modules\support\ServicesStubSimilaritycheckController;
use Zend_Controller_Action_HelperBroker;
use Zend_Controller_Request_HttpTestCase;
use Zend_Db_Adapter_Pdo_Sqlite;
use Zend_Registry;

require_once dirname(__DIR__, 3) . '/library/Episciences/Security/SecurityLogCaptureTrait.php';

/**
 * Similarity check endpoints of the paper page (spec §6.2 to §6.4): who may use them, CSRF, methods, answers.
 * What the buttons do with the checks is covered by PaperSimilarityTest.
 */
final class SimilaritycheckControllerTest extends ControllerTestCase
{
    use ChecksInState;
    use SecurityLogCaptureTrait;
    use TcaTestTrait;

    private const int DOCID = 5151;
    private const int AUTHOR_UID = 77;
    private const string SUBMISSION_ID = 'e884f478-9757-41c7-80da-37b94ebb2838';
    private const string VIEWER_URL = 'https://crossref.turnitin.example/viewer/launch?token=secret-bearer-token';

    private ?Zend_Db_Adapter_Pdo_Sqlite $tcaDb = null;
    private ?SpyMessageBus $bus = null;
    private ?MockHandler $turnitin = null;
    private ?string $journalFiles = null;
    private mixed $previousReviewSettings = null;

    #[\Override]
    public static function setUpBeforeClass(): void
    {
        self::loadController('journal', 'SimilaritycheckController');
        require_once dirname(__DIR__, 2) . '/support/ServicesStubSimilaritycheckController.php';
    }

    #[\Override]
    protected function setUp(): void
    {
        Episciences_User_AssignmentsManager::setCachePool(new ArrayAdapter(0, false));
        Zend_Controller_Action_HelperBroker::getStaticHelper('viewRenderer')->view?->clearVars();
        $this->previousReviewSettings = Zend_Registry::isRegistered('reviewSettings') ? Zend_Registry::get('reviewSettings') : null;
        Zend_Registry::set('reviewSettings', []);

        $this->tcaDb = TcaTestDatabase::create();
        $this->bus = new SpyMessageBus();
        $this->turnitin = new MockHandler();
        $this->journalFiles = sys_get_temp_dir() . '/tca_controller_' . bin2hex(random_bytes(6));
        ServicesStubSimilaritycheckController::$services = new TcaServices(
            self::tcaConfig(),
            new Logger('tca', [new TestHandler()]),
            $this->turnitin,
            new RetryPolicy(maxAttempts: 1),
            new ArrayAdapter(0, false),
            $this->tcaDb,
            self::queueOver($this->bus),
            null,
            new JournalFilesReportStorage(fn(int $rvId): ?string => $this->journalFiles)
        );
        ServicesStubSimilaritycheckController::$sentReport = null;
        ServicesStubSimilaritycheckController::$sentHeaders = null;
        ServicesStubSimilaritycheckController::$unconfigured = false;
    }

    #[\Override]
    protected function tearDown(): void
    {
        ServicesStubSimilaritycheckController::$services = null;
        ServicesStubSimilaritycheckController::$unconfigured = false;
        Episciences_User_AssignmentsManager::setCachePool(new ArrayAdapter(0, false));
        if ($this->previousReviewSettings === null) {
            Zend_Registry::getInstance()->offsetUnset('reviewSettings');
        } else {
            Zend_Registry::set('reviewSettings', $this->previousReviewSettings);
        }
        if ($this->journalFiles !== null && is_dir($this->journalFiles)) {
            exec('rm -rf ' . escapeshellarg($this->journalFiles));
        }
    }

    // Access (spec §6.2) ----------------------------------------------------------------------------------------

    /** @return array<string, array{list<string>, bool}> */
    public static function rolesProvider(): array
    {
        return [
            'chief editor' => [[Episciences_Acl::ROLE_CHIEF_EDITOR], false],
            'administrator' => [[Episciences_Acl::ROLE_ADMIN], false],
            'secretary' => [[Episciences_Acl::ROLE_SECRETARY], false],
            'assigned editor' => [[Episciences_Acl::ROLE_EDITOR], true],
            'assigned guest editor' => [[Episciences_Acl::ROLE_GUEST_EDITOR], true],
            'platform administrator' => [[Episciences_Acl::ROLE_ROOT], false],
        ];
    }

    /** @param list<string> $roles */
    #[DataProvider('rolesProvider')]
    public function testTheAllowedRolesGetThePanel(array $roles, bool $assigned): void
    {
        $this->logInAs($roles);
        $this->givenPaper();
        if ($assigned) {
            $this->givenEditorOfThePaper(self::UID);
        }

        $result = $this->askStatus();

        self::assertSame(200, $result->statusCode());
        self::assertStringContainsString("Lancer l'analyse anti-plagiat Turnitin", (string)$result->json()['panel']);
    }

    public function testAnEditorWhoIsNotAssignedIsRefusedAndLogged(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_EDITOR]);
        $this->givenPaper();

        $result = $this->askStatus();

        self::assertSame(403, $result->statusCode());
        self::assertSame("Vous n'avez pas les droits suffisants pour accéder à cet article", $result->json()['message']);
        self::assertContains([AccessLog::HTTP_FORBIDDEN, 'similarity_check_role'], $this->loggedEvents());
    }

    /** @return array<string, array{string, bool}> */
    public static function actionsProvider(): array
    {
        return ['status' => ['status', false], 'start' => ['start', true], 'refresh' => ['refresh', true], 'retry' => ['retry', true], 'viewer' => ['viewer', true], 'pdf' => ['pdf', false]];
    }

    #[DataProvider('actionsProvider')]
    public function testEveryActionIsRefusedToAnEditorWhoIsNotAssigned(string $action, bool $change): void
    {
        $this->logInAs([Episciences_Acl::ROLE_EDITOR]);
        $this->givenPaper();
        $this->completeCheck();
        $request = match (true) {
            $change => $this->xhrPostRequest(['docid' => self::DOCID], true),
            $action === 'pdf' => $this->getRequest(['docid' => self::DOCID]),
            default => $this->xhrGet(),
        };

        $result = $this->dispatch(ServicesStubSimilaritycheckController::class, $action, $request);

        self::assertSame(403, $result->statusCode());
        self::assertStringNotContainsString('token=', $result->body());
        self::assertNull(ServicesStubSimilaritycheckController::$sentReport);
        self::assertSame([], $this->bus?->dispatched);
    }

    public function testAGuestEditorWhoIsNotAssignedIsRefused(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_GUEST_EDITOR]);
        $this->givenPaper();

        self::assertSame(403, $this->askStatus()->statusCode());
    }

    public function testThePagePanelIsShownToTheUsersTheEndpointsAccept(): void
    {
        $this->givenPaper();
        $paper = Episciences_PapersManager::get(self::DOCID, false);
        self::assertInstanceOf(Episciences_Paper::class, $paper);
        $similarity = new PaperSimilarity(ServicesStubSimilaritycheckController::$services ?? throw new \LogicException());

        $this->logInAs([Episciences_Acl::ROLE_EDITOR]);
        self::assertNull($similarity->forPaperPage($paper), 'editor not assigned');

        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        self::assertNotNull($similarity->forPaperPage($paper));
    }

    // Paper list (spec §6.5) -------------------------------------------------------------------------------------

    public function testTheListColumnIsShownWhenTheJournalUsesTheCheck(): void
    {
        $similarity = $this->paperSimilarity();
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $this->givenPaper();
        self::assertTrue($similarity->listColumnShown(RVID), 'switched on');

        $this->tcaDb?->update('REVIEW_SETTING', ['VALUE' => '0'], ['RVID = ?' => RVID]);
        self::assertFalse($similarity->listColumnShown(RVID), 'switched off, never used');

        $this->completeCheck();
        self::assertTrue($similarity->listColumnShown(RVID), 'switched off, but checks were made');

        $this->logInAs([Episciences_Acl::ROLE_REVIEWER]);
        self::assertFalse($similarity->listColumnShown(RVID));
    }

    public function testTheListBadgesFollowTheAccessToEachPaper(): void
    {
        $this->givenPaper();
        $this->completeCheck();
        $paper = Episciences_PapersManager::get(self::DOCID, false);
        self::assertInstanceOf(Episciences_Paper::class, $paper);

        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $badges = $this->paperSimilarity()->listBadges([$paper]);
        self::assertSame(12.0, $badges[self::DOCID]?->score);

        $this->logInAs([Episciences_Acl::ROLE_EDITOR]);
        self::assertSame([self::DOCID => null], $this->paperSimilarity()->listBadges([$paper]), 'editor not assigned: no score');

        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $hidden = static fn(Episciences_Paper $listed): bool => (int)$listed->getDocid() === self::DOCID;
        self::assertSame([self::DOCID => null], $this->paperSimilarity()->listBadges([$paper], $hidden), 'own submission or conflict: no score');

        $this->givenCoAuthorOfThePaper(self::UID);
        $coAuthorQueries = fn(): int => count(array_filter($this->db->selects(), static fn(string $sql): bool => str_contains($sql, "ROLEID = 'coauthor'")));
        $before = $coAuthorQueries();
        self::assertSame([self::DOCID => null], $this->paperSimilarity()->listBadges([$paper, $paper]), 'co-author: no score');
        self::assertSame($before + 1, $coAuthorQueries(), 'one query for the page');
    }

    public function testTheListIsSortedByScoreOnlyByThoseWhoSeeEveryScore(): void
    {
        $order = ['similarity_sort DESC', 'when ASC'];

        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        self::assertSame($order, PaperSimilarity::allowedListOrder($order, true));
        self::assertSame(['when ASC'], PaperSimilarity::allowedListOrder($order, false), 'column not shown');

        $this->logInAs([Episciences_Acl::ROLE_EDITOR]);
        self::assertSame(['when ASC'], PaperSimilarity::allowedListOrder($order, true));
    }

    public function testTheSortByScoreJoinsTheLatestCheckOfEachVersionOfTheJournal(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $sql = (string)Episciences_PapersManager::getListQuery(['order' => ['similarity_sort DESC']]);

        self::assertStringContainsString('LEFT JOIN (SELECT `tca_check`.`docid` AS `sort_docid`', $sql);
        self::assertStringContainsString('MAX(tca_latest.id)', $sql);
        self::assertStringContainsString('(tca_latest.rvid = ' . RVID . ')', $sql);
        self::assertStringContainsString('GROUP BY `tca_latest`.`docid`', $sql);
        self::assertStringContainsString('ORDER BY `sort_similarity`.`sort_score` DESC', $sql);
        self::assertStringContainsString('tca_check.owner_uid <> ', $sql, 'the rank of the own submissions is hidden too');
        self::assertMatchesRegularExpression("/tca_check\\.docid NOT IN \\(+SELECT `USER_ASSIGNMENT`\\.`ITEMID`.*ROLEID = 'coauthor'.*UID IN \\(" . self::UID . '\\)/s', $sql, 'and of the versions the user is a co-author of');
    }

    public function testTheSortByScoreLeavesOutThePapersInConflictOfInterest(): void
    {
        $db = \Zend_Db_Table_Abstract::getDefaultAdapter();

        self::assertSame('papers.DOCID = sort_similarity.sort_docid', Episciences_PapersManager::similaritySortCondition($db, []));

        $condition = Episciences_PapersManager::similaritySortCondition($db, [42 => ['yes', 'later'], 7 => ['yes']]);
        self::assertStringContainsString('pc.paper_id = papers.PAPERID AND pc.`by` = 42', $condition);
        self::assertStringContainsString("'later') NOT IN ('yes', 'later')", $condition, 'no answer counts as later');
        self::assertStringContainsString("pc.`by` = 7), 'later') NOT IN ('yes')", $condition);
    }

    public function testADeletedPaperShowsItsReportsButCannotBeChecked(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $this->givenPaper(RVID, null, ['STATUS' => Episciences_Paper::STATUS_DELETED]);

        $status = $this->askStatus();
        $start = $this->dispatch(ServicesStubSimilaritycheckController::class, 'start', $this->xhrPostRequest(['docid' => self::DOCID], true));

        self::assertSame(200, $status->statusCode());
        self::assertStringNotContainsString('data-similarity-action="start"', (string)$status->json()['panel']);
        self::assertSame(403, $start->statusCode());
        self::assertNotSame('', (string)$start->json()['message'], 'the refusal is explained');
        self::assertNull($this->checks()->latestForDocId(self::DOCID));
    }

    public function testACopyEditorOfThePaperIsRefused(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_COPY_EDITOR]);
        $this->givenPaper();
        $this->db->respondTo('/FROM `USER_ASSIGNMENT`/', static fn(string $sql): array => str_contains($sql, "ROLEID = 'copyeditor'")
            ? [['UID' => self::UID, 'STATUS' => 'active', 'WHEN' => '2026-01-01 00:00:00', 'LANGUEID' => 'fr', 'SCREEN_NAME' => 'Copy editor']]
            : []);

        self::assertSame(403, $this->askStatus()->statusCode());
    }

    /**
     * A co-author is refused whatever their role (the submitter is refused by the paper access rules of the page),
     * even when the journal does not use the conflict of interest declarations.
     */
    #[DataProvider('actionsProvider')]
    public function testEveryActionIsRefusedToACoAuthorOfThePaper(string $action, bool $change): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $this->givenPaper();
        $this->completeCheck();
        $this->givenCoAuthorOfThePaper(self::UID);
        $request = match (true) {
            $change => $this->xhrPostRequest(['docid' => self::DOCID], true),
            $action === 'pdf' => $this->getRequest(['docid' => self::DOCID]),
            default => $this->xhrGet(),
        };

        $result = $this->dispatch(ServicesStubSimilaritycheckController::class, $action, $request);

        self::assertSame(403, $result->statusCode());
        self::assertSame([], $this->bus?->dispatched);
        self::assertNull(ServicesStubSimilaritycheckController::$sentReport);
    }

    public function testACoAuthorOfThePaperGetsNoPanelOnThePaperPage(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $this->givenPaper();
        $this->completeCheck();
        $paper = Episciences_PapersManager::get(self::DOCID, false);
        self::assertInstanceOf(Episciences_Paper::class, $paper);
        self::assertNotNull($this->paperSimilarity()->forPaperPage($paper), 'not a co-author: the panel is shown');

        $this->givenCoAuthorOfThePaper(self::UID);

        self::assertNull($this->paperSimilarity()->forPaperPage($paper));
    }

    public function testAReviewerAndTheAuthorAreRefused(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_REVIEWER]);
        $this->givenPaper();
        self::assertSame(403, $this->askStatus()->statusCode());

        $this->logInAs([Episciences_Acl::ROLE_SECRETARY], self::AUTHOR_UID);
        self::assertSame(403, $this->askStatus()->statusCode(), 'own submission');
    }

    #[DataProvider('actionsProvider')]
    public function testAPaperOfAnotherJournalIsUnknownToEveryAction(string $action, bool $change): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $this->givenPaper(9999);
        $request = match (true) {
            $change => $this->xhrPostRequest(['docid' => self::DOCID], true),
            $action === 'pdf' => $this->getRequest(['docid' => self::DOCID]),
            default => $this->xhrGet(),
        };

        $result = $this->dispatch(ServicesStubSimilaritycheckController::class, $action, $request);

        self::assertSame(404, $result->statusCode());
        self::assertSame('', $result->body(), 'answered as an unknown paper');
        self::assertSame([], $this->bus?->dispatched);
    }

    // Methods and CSRF ------------------------------------------------------------------------------------------

    public function testAChangeRequiresAScriptPostWithTheRequestToken(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $this->givenPaper();

        $get = $this->dispatch(ServicesStubSimilaritycheckController::class, 'start', $this->xhrGet());
        $withoutToken = $this->dispatch(ServicesStubSimilaritycheckController::class, 'start', $this->xhrPostRequest(['docid' => self::DOCID]));
        $notAScript = $this->dispatch(ServicesStubSimilaritycheckController::class, 'start', $this->postRequest(['docid' => self::DOCID], true));

        self::assertSame([405, 403, 405], [$get->statusCode(), $withoutToken->statusCode(), $notAScript->statusCode()]);
        self::assertSame('POST', $get->header('Allow'));
        self::assertStringContainsString('Votre session a expiré', (string)$withoutToken->json()['message']);
        self::assertSame([], $this->bus?->dispatched);
    }

    // Buttons ---------------------------------------------------------------------------------------------------

    public function testStartQueuesTheCheckAndAnswersTheRunningPanel(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $this->givenPaper();

        $result = $this->dispatch(ServicesStubSimilaritycheckController::class, 'start', $this->xhrPostRequest(['docid' => self::DOCID], true));

        $answer = $result->json();
        self::assertSame(200, $result->statusCode());
        self::assertTrue($answer['done']);
        self::assertStringContainsString('data-waiting="1"', (string)$answer['panel']);
        self::assertStringContainsString("L'analyse a été lancée", (string)$answer['message']);
        self::assertStringContainsString('Analyse en cours', (string)$answer['panel']);
        $check = $this->checks()->latestForDocId(self::DOCID);
        self::assertNotNull($check);
        self::assertSame([self::UID, self::AUTHOR_UID], [$check->submitterUid, $check->ownerUid], 'the editor submits, the author owns');
        self::assertSame(RVID, $check->rvId);
        self::assertEquals([new CheckSimilarityMessage($check->id, self::DOCID)], $this->bus?->dispatched);
    }

    public function testStartIsRefusedForAJournalThatHasNotSwitchedTheCheckOn(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $this->givenPaper(RVID, []);

        $answer = $this->dispatch(ServicesStubSimilaritycheckController::class, 'start', $this->xhrPostRequest(['docid' => self::DOCID], true))->json();

        self::assertFalse($answer['done']);
        self::assertSame("Le contrôle de similarité n'est pas activé pour cette revue.", $answer['message']);
        self::assertStringNotContainsString("Lancer l'analyse", (string)$answer['panel']);
        self::assertNull($this->checks()->latestForDocId(self::DOCID));
    }

    public function testAForgedStartOnACheckedVersionBillsNothing(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $this->givenPaper();
        $this->completeCheck();

        $answer = $this->dispatch(ServicesStubSimilaritycheckController::class, 'start', $this->xhrPostRequest(['docid' => self::DOCID], true))->json();

        self::assertFalse($answer['done']);
        self::assertSame('Cette version a déjà été analysée.', $answer['message']);
        self::assertSame([], $this->bus?->dispatched);
    }

    public function testRefreshAndRetryAnswerWithThePanel(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $this->givenPaper();

        foreach (['refresh' => 'Aucune étape', 'retry' => 'Aucune analyse interrompue'] as $action => $message) {
            $result = $this->dispatch(ServicesStubSimilaritycheckController::class, $action, $this->xhrPostRequest(['docid' => self::DOCID], true));

            self::assertSame(200, $result->statusCode(), $action);
            self::assertFalse($result->json()['done']);
            self::assertStringContainsString($message, (string)$result->json()['message']);
            self::assertStringContainsString('similarity-check-state', (string)$result->json()['panel']);
            self::assertSame('private, no-store', $result->header('Cache-Control'), 'the panel carries the score');
        }
    }

    public function testTheViewerUrlIsOnlyInTheAnswerAndNotCached(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $this->givenPaper();
        $this->completeCheck();
        $this->turnitin?->append(new Response(200, ['Content-Type' => 'application/json'], (string)json_encode(['viewer_url' => self::VIEWER_URL])));

        $result = $this->dispatch(ServicesStubSimilaritycheckController::class, 'viewer', $this->xhrPostRequest(['docid' => self::DOCID], true));

        self::assertSame(['done' => true, 'url' => self::VIEWER_URL], $result->json());
        self::assertSame('private, no-store', $result->header('Cache-Control'));
    }

    public function testThePdfIsSentOnlyWhenItIsArchived(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $this->givenPaper();

        $none = $this->dispatch(ServicesStubSimilaritycheckController::class, 'pdf', $this->getRequest(['docid' => self::DOCID]));
        self::assertSame(404, $none->statusCode());
        self::assertNull(ServicesStubSimilaritycheckController::$sentReport);

        $path = $this->completeCheck();
        file_put_contents($path, '%PDF-1.7');
        $this->dispatch(ServicesStubSimilaritycheckController::class, 'pdf', $this->getRequest(['docid' => self::DOCID]));

        self::assertSame($path, ServicesStubSimilaritycheckController::$sentReport);
        self::assertSame('similarity-report-' . self::DOCID . '.pdf', ServicesStubSimilaritycheckController::$sentFilename);
    }

    public function testTheViewerIsRefusedWithAReasonUntilTheReportIsReady(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $this->givenPaper();

        $result = $this->dispatch(ServicesStubSimilaritycheckController::class, 'viewer', $this->xhrPostRequest(['docid' => self::DOCID], true));

        self::assertSame(200, $result->statusCode());
        self::assertSame(['done' => false, 'message' => PaperSimilarity::REPORT_UNAVAILABLE], $result->json());
        self::assertSame(0, $this->turnitin?->count(), 'Turnitin is not called for a report that does not exist');
    }

    public function testThePdfIsSentAsADownloadKeptOutOfSharedCaches(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $this->givenPaper();
        $path = $this->completeCheck();
        file_put_contents($path, '%PDF-1.7');

        $this->dispatch(ServicesStubSimilaritycheckController::class, 'pdf', $this->getRequest(['docid' => self::DOCID]));

        $headers = ServicesStubSimilaritycheckController::$sentHeaders ?? [];
        self::assertContains('Content-Type: application/pdf', $headers);
        self::assertContains('Content-Length: 8', $headers);
        self::assertContains('Content-Disposition: attachment;filename="similarity-report-' . self::DOCID . '.pdf"', $headers);
        $cacheHeaders = array_values(array_filter($headers, static fn(string $header): bool => preg_match('/^(Pragma|Cache-Control|Expires):/i', $header) === 1));
        self::assertSame(['Cache-Control: private, no-store'], $cacheHeaders);
    }

    /** A platform without Turnitin configuration (no API key) answers every action, and calls nothing. */
    #[DataProvider('actionsProvider')]
    public function testEveryActionIsUnavailableOnAPlatformWithoutTurnitin(string $action, bool $change): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $this->givenPaper();
        ServicesStubSimilaritycheckController::$unconfigured = true;
        $request = $change ? $this->xhrPostRequest(['docid' => self::DOCID], true) : $this->xhrGet();

        $result = $this->dispatch(ServicesStubSimilaritycheckController::class, $action, $request);

        self::assertSame(503, $result->statusCode());
        self::assertSame(['done' => false, 'message' => "Le contrôle de similarité n'est pas disponible sur cette plateforme."], $result->json());
        self::assertSame([], $this->bus?->dispatched);
        self::assertNull(ServicesStubSimilaritycheckController::$sentReport);
    }

    // Fixtures --------------------------------------------------------------------------------------------------

    /**
     * @param array<string, mixed>|null $journalSettings null: the check switched on
     * @param array<string, mixed> $columns columns of the paper row
     */
    private function givenPaper(int $rvid = RVID, ?array $journalSettings = null, array $columns = []): void
    {
        $journalSettings ??= [JournalSettings::ENABLED => '1'];
        // The page and the Turnitin services read the same table in production: both test databases hold it
        $this->givenJournal($journalSettings);
        foreach ($journalSettings as $setting => $value) {
            $this->tcaDb?->insert('REVIEW_SETTING', ['RVID' => RVID, 'SETTING' => $setting, 'VALUE' => $value]);
        }
        $row = [
            'DOCID' => self::DOCID,
            'PAPERID' => self::DOCID,
            'RVID' => $rvid,
            'VID' => 0,
            'SID' => 0,
            'UID' => self::AUTHOR_UID,
            'STATUS' => Episciences_Paper::STATUS_SUBMITTED,
            'VERSION' => 1,
            'IDENTIFIER' => '1234',
            'REPOID' => 1,
            'FLAG' => 'submitted',
            'WHEN' => '2026-01-01 00:00:00',
            'SUBMISSION_DATE' => '2026-01-01 00:00:00',
            'MODIFICATION_DATE' => '2026-01-01 00:00:00',
        ];
        $row = array_merge($row, $columns);

        $this->db->respondTo('/FROM `PAPERS`/', static function (string $sql) use ($row, $rvid): array {
            $scopedRvid = preg_match('/\bRVID = (\d+)/', $sql, $matches) === 1 ? (int)$matches[1] : null;

            return $scopedRvid === null || $scopedRvid === $rvid ? [$row] : [];
        });
    }

    private function givenCoAuthorOfThePaper(int $uid): void
    {
        $this->db->respondTo('/FROM `USER_ASSIGNMENT`/', static fn(string $sql): array => str_contains($sql, "ROLEID = 'coauthor'") && str_contains($sql, "UID IN ($uid)")
            ? [['ITEMID' => self::DOCID]]
            : []);
    }

    private function givenEditorOfThePaper(int $uid): void
    {
        $this->db->respondTo('/FROM `USER_ASSIGNMENT`/', static fn(string $sql): array => str_contains($sql, "ROLEID = 'editor'")
            ? [['UID' => $uid, 'STATUS' => 'active', 'WHEN' => '2026-01-01 00:00:00', 'LANGUEID' => 'fr', 'SCREEN_NAME' => 'Editor']]
            : []);
    }

    /** A COMPLETE check of the paper with a score; returns the absolute path of its report. */
    private function completeCheck(): string
    {
        $check = $this->checks()->create(self::DOCID, self::DOCID, RVID, self::AUTHOR_UID, self::UID);
        self::assertNotNull($check);
        self::advance($this->checks(), $check->id, SubmissionState::PDF_REQUESTED, self::SUBMISSION_ID, 'pdf-1');
        $storage = new JournalFilesReportStorage(fn(int $rvId): ?string => $this->journalFiles);
        $paths = $storage->reportPath($this->checks()->get($check->id), 'pdf-1');
        self::assertTrue($this->checks()->markComplete($check->id, 'pdf-1', $paths['relative']));
        $this->tcaDb?->update('tca_submissions', ['overall_match_percentage' => 12], ['id = ?' => $check->id]);

        return $paths['absolute'];
    }

    private function paperSimilarity(): PaperSimilarity
    {
        return new PaperSimilarity(ServicesStubSimilaritycheckController::$services ?? throw new \LogicException('No services.'));
    }

    private function checks(): SubmissionRepository
    {
        return new SubmissionRepository($this->tcaDb);
    }

    private function askStatus(): DispatchResult
    {
        return $this->dispatch(ServicesStubSimilaritycheckController::class, 'status', $this->xhrGet());
    }

    private function xhrGet(): Zend_Controller_Request_HttpTestCase
    {
        $request = $this->getRequest(['docid' => self::DOCID]);
        $request->setHeader('X-Requested-With', 'XMLHttpRequest');

        return $request;
    }
}
