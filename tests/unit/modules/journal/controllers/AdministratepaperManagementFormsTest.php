<?php

declare(strict_types=1);

namespace unit\modules\journal\controllers;

use AdministratepaperController;
use Ccsd_Db_Adapter_Cas;
use Ccsd_View_Helper_Message;
use Episciences_Acl;
use Episciences_Paper;
use Episciences_Rating_Report;
use Episciences_Reviewer;
use Episciences_Tools;
use Episciences_User_AssignmentsManager;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionProperty;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use unit\library\Episciences\Security\SecurityLogCaptureTrait;
use unit\modules\ControllerTestCase;
use unit\modules\support\RecordingDbAdapter;
use Zend_Controller_Action_Helper_ViewRenderer;
use Zend_Controller_Action_HelperBroker;
use Zend_Controller_Front;
use Zend_Db_Adapter_Abstract;
use Zend_Layout_Controller_Action_Helper_Layout;

require_once dirname(__DIR__, 3) . '/library/Episciences/Security/SecurityLogCaptureTrait.php';

/**
 * Forms of the paper management page: editors, copy editors, reviewers, ratings, co-authors, monitoring refusal,
 * and the sorting of the list of papers.
 */
final class AdministratepaperManagementFormsTest extends ControllerTestCase
{
    use SecurityLogCaptureTrait;

    private const int DOCID = 12;
    private const int EDITOR_UID = 78;
    private const int CO_AUTHOR_UID = 79;

    private ?Zend_Db_Adapter_Abstract $previousCasAdapter = null;

    private bool $previousLayoutEnabled = true;

    private bool $previousNoRender = false;

    #[\Override]
    public static function setUpBeforeClass(): void
    {
        self::loadController('journal', 'AdministratepaperController');
    }

    #[\Override]
    protected function setUp(): void
    {
        Episciences_User_AssignmentsManager::setCachePool(new ArrayAdapter(0, false));
        // Accounts are never read from a real CAS database
        $casDb = new RecordingDbAdapter();
        $casDb->respondTo('/^DESCRIBE `T_UTILISATEURS`/', array_map(
            static fn(string $column): array => ['Field' => $column, 'Type' => 'varchar(255)', 'Null' => 'YES', 'Key' => $column === 'UID' ? 'PRI' : '', 'Default' => null, 'Extra' => ''],
            ['UID', 'USERNAME', 'EMAIL', 'CIV', 'FIRSTNAME', 'MIDDLENAME', 'LASTNAME', 'TIME_REGISTERED', 'TIME_MODIFIED', 'VALID']
        ));
        $property = new ReflectionProperty(Ccsd_Db_Adapter_Cas::class, 'cas_adapter');
        $previous = $property->getValue();
        $this->previousCasAdapter = $previous instanceof Zend_Db_Adapter_Abstract ? $previous : null;
        $property->setValue(null, $casDb);

        $router = Zend_Controller_Front::getInstance()->getRouter();
        if (!$router->hasRoute('default')) {
            $router->addDefaultRoutes();
        }
        // The layout and the view rendering are on, as at the start of a request
        $this->previousLayoutEnabled = self::layoutHelper()->getLayoutInstance()->isEnabled();
        $this->previousNoRender = self::viewRenderer()->getNoRender();
        self::layoutHelper()->getLayoutInstance()->enableLayout();
        self::viewRenderer()->setNoRender(false);
        foreach (['success', Ccsd_View_Helper_Message::MSG_ERROR, 'error'] as $namespace) {
            self::takeFlashMessages($namespace);
        }

        $this->givenJournal();
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
    }

    #[\Override]
    protected function tearDown(): void
    {
        Episciences_User_AssignmentsManager::setCachePool(new ArrayAdapter(0, false));
        (new ReflectionProperty(Ccsd_Db_Adapter_Cas::class, 'cas_adapter'))->setValue(null, $this->previousCasAdapter);
        $layout = self::layoutHelper()->getLayoutInstance();
        $this->previousLayoutEnabled ? $layout->enableLayout() : $layout->disableLayout();
        self::viewRenderer()->setNoRender($this->previousNoRender);
        foreach (['success', Ccsd_View_Helper_Message::MSG_ERROR, 'error'] as $namespace) {
            self::takeFlashMessages($namespace);
        }
    }

    private static function layoutHelper(): Zend_Layout_Controller_Action_Helper_Layout
    {
        $helper = Zend_Controller_Action_HelperBroker::getStaticHelper('layout');
        self::assertInstanceOf(Zend_Layout_Controller_Action_Helper_Layout::class, $helper);

        return $helper;
    }

    private static function viewRenderer(): Zend_Controller_Action_Helper_ViewRenderer
    {
        $helper = Zend_Controller_Action_HelperBroker::getStaticHelper('viewRenderer');
        self::assertInstanceOf(Zend_Controller_Action_Helper_ViewRenderer::class, $helper);

        return $helper;
    }

    /**
     * @return list<string> messages of the namespace, which is emptied
     */
    private static function takeFlashMessages(string $namespace): array
    {
        $flash = Zend_Controller_Action_HelperBroker::getStaticHelper('FlashMessenger');
        $messages = $flash->setNamespace($namespace)->getCurrentMessages();
        $flash->clearCurrentMessages();

        return array_values($messages);
    }

    private function givenPaper(): void
    {
        $this->db->respondTo('/FROM `PAPERS`/', [[
            'DOCID' => self::DOCID,
            'PAPERID' => self::DOCID,
            'RVID' => RVID,
            'VID' => 0,
            'SID' => 0,
            'UID' => 99,
            'STATUS' => Episciences_Paper::STATUS_BEING_REVIEWED,
            'VERSION' => 1,
            'IDENTIFIER' => '0123.45678',
            'REPOID' => 2,
            'FLAG' => 'submitted',
            'WHEN' => '2026-01-01 00:00:00',
            'SUBMISSION_DATE' => '2026-01-01 00:00:00',
            'MODIFICATION_DATE' => '2026-01-01 00:00:00',
        ]]);
    }

    private function assertNothingWritten(): void
    {
        self::assertSame([], $this->db->inserts());
        self::assertSame([], $this->db->updates());
        self::assertSame([], $this->db->deletes());
    }

    // ------------------------------------------------------------------
    // Editors
    // ------------------------------------------------------------------

    public function testAssignedEditorPostedAgainIsKept(): void
    {
        $this->givenPaper();
        // Latest assignment of each editor of the paper, keyed by UID (see Episciences_PapersManager::getEditors())
        $this->db->respondTo('/FROM `USER_ASSIGNMENT`/', static fn(string $sql): array => str_contains($sql, "ROLEID = 'editor'")
            ? [['UID' => self::EDITOR_UID, 'STATUS' => 'active', 'WHEN' => '2026-01-01 00:00:00', 'LANGUEID' => 'fr', 'SCREEN_NAME' => 'Editor']]
            : []);

        // Posted ids are compared as numbers with the assigned ones
        $result = $this->dispatch(AdministratepaperController::class, 'saveeditors', $this->postRequest([
            'docid' => (string)self::DOCID,
            'type' => 'editors',
            'editors' => ['0' . self::EDITOR_UID],
        ], true));

        self::assertSame(['result' => true], $result->json());
        $this->assertNothingWritten();
    }

    // ------------------------------------------------------------------
    // Script answers
    // ------------------------------------------------------------------

    /**
     * @return iterable<string, array{string, array<string, string>}>
     */
    public static function scriptAnswers(): iterable
    {
        yield 'copy editors' => ['savecopyeditors', ['docid' => (string)self::DOCID, 'type' => 'copyeditors']];
        yield 'reviewer removal' => ['savereviewerremoval', ['aid' => '5', 'status' => Episciences_Reviewer::STATUS_UNINVITED]];
    }

    /**
     * @param array<string, string> $query
     */
    #[DataProvider('scriptAnswers')]
    public function testScriptAnswerIsNotWrappedInTheLayout(string $action, array $query): void
    {
        $result = $this->dispatch(AdministratepaperController::class, $action, $this->getRequest($query));

        self::assertGreaterThanOrEqual(400, $result->statusCode());
        self::assertFalse(self::layoutHelper()->getLayoutInstance()->isEnabled());
        self::assertTrue(self::viewRenderer()->getNoRender());
        $this->assertNothingWritten();
    }

    // ------------------------------------------------------------------
    // Monitoring refusal
    // ------------------------------------------------------------------

    public function testMonitoringRefusalIsOnlyPosted(): void
    {
        $this->givenPaper();
        $request = $this->postRequest([
            'confirm_refused_monitoring' => 'Confirmer',
            'refused_monitoring_comment' => 'Out of scope',
        ], true)->setQuery(['id' => (string)self::DOCID]);
        $request->setMethod('GET');

        $result = $this->dispatch(AdministratepaperController::class, 'saverefusedmonitoring', $request);

        self::assertSame('/administratepaper/assigned', $result->redirectUrl());
        self::assertSame([], $this->db->queries(), 'the paper is not read');
        $this->assertNothingWritten();
    }

    // ------------------------------------------------------------------
    // Rating
    // ------------------------------------------------------------------

    public function testRatingNotCompletedIsNotReopened(): void
    {
        $this->givenPaper();
        // A rating in progress (without docid nor reviewer, the report is not looked for on disk)
        $this->db->respondTo('/FROM `' . T_REVIEWER_REPORTS . '`/', [['ID' => 3, 'STATUS' => Episciences_Rating_Report::STATUS_PENDING]]);

        $request = $this->xhrPostRequest([], true, ['id' => (string)self::DOCID, 'reviewer_uid' => '77']);
        $result = $this->dispatch(AdministratepaperController::class, 'refreshrating', $request);

        self::assertSame('/administratepaper/view/id/' . self::DOCID, $result->redirectUrl());
        self::assertSame(
            ["Vous n'avez pas les droits suffisants pour changer le statut de cette relecture"],
            self::takeFlashMessages(Ccsd_View_Helper_Message::MSG_ERROR)
        );
        self::assertSame([], self::takeFlashMessages('success'));
        $this->assertNothingWritten();
    }

    // ------------------------------------------------------------------
    // Co-authors
    // ------------------------------------------------------------------

    public function testCoAuthorWithAnAccountOfTheJournalIsAddedWithASuccessMessage(): void
    {
        $this->givenPaper();
        $this->db->respondTo('/FROM `' . T_USERS . '`/', [['uuid' => 'a2b0e7f4-0000-4000-8000-000000000079', 'nombre' => 1]]);
        $this->db->respondTo('/FROM `' . T_USER_ROLES . '`/', [['ROLEID' => Episciences_Acl::ROLE_MEMBER]]);

        $result = $this->dispatch(AdministratepaperController::class, 'addcoauthor', $this->postRequest([
            'docId' => (string)self::DOCID,
            'selectedUserId' => (string)self::CO_AUTHOR_UID,
        ], true));

        self::assertSame('/administratepaper/view?id=' . self::DOCID, $result->redirectUrl());
        self::assertSame(['Utilisateur ajouté en tant que co-auteur'], self::takeFlashMessages('success'));
        self::assertSame([], self::takeFlashMessages('error'));
        self::assertSame(self::CO_AUTHOR_UID, (int)$this->db->inserts()[0]['values']['UID']);
    }

    // ------------------------------------------------------------------
    // List of papers
    // ------------------------------------------------------------------

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function sortableTeamColumns(): iterable
    {
        yield 'reviewers' => ['6', 'reviewer_sort'];
        yield 'editors' => ['7', 'editor_sort'];
        yield 'copy editors' => ['8', 'copyeditor_sort'];
        yield 'contributor' => ['9', 'contributor_sort'];
    }

    #[DataProvider('sortableTeamColumns')]
    public function testListOfPapersIsSortedByTheTeamColumns(string $column, string $sortKey): void
    {
        $order = Episciences_Tools::dataTableOrder([['column' => $column, 'dir' => 'desc']], AdministratepaperController::DATATABLE_COLUMNS);

        self::assertSame([$sortKey . ' DESC'], $order);
    }
}
