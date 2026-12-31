<?php

declare(strict_types=1);

namespace unit\modules\journal\controllers;

use AdministratepaperController;
use Ccsd_Db_Adapter_Cas;
use Ccsd_User_Models_UserMapper;
use DOMDocument;
use DOMElement;
use Episciences\Messenger\Enqueue\BoundedRetryDispatcher;
use Episciences\Next\Enqueue\NextRevalidationQueuePort;
use Episciences\Next\RevalidationService;
use Episciences_Acl;
use Episciences_Mail_TemplatesManager;
use Episciences_Paper;
use Episciences_Review;
use Episciences_User;
use Episciences_User_Assignment;
use Episciences_User_AssignmentsManager;
use Episciences_Volume;
use ReflectionProperty;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use unit\library\Episciences\Messenger\Enqueue\RestoresStaticQueuePort;
use unit\library\Episciences\Messenger\Enqueue\SpyEnqueueFailureStore;
use unit\library\Episciences\Messenger\Enqueue\SpyMessageBus;
use unit\modules\ControllerTestCase;
use unit\modules\support\DispatchResult;
use unit\modules\support\RecordingDbAdapter;
use Zend_Controller_Action_HelperBroker;
use Zend_Controller_Front;
use Zend_Controller_Request_HttpTestCase;
use Zend_Controller_Router_Interface;
use Zend_Controller_Router_Rewrite;
use Zend_Db_Adapter_Abstract;
use Zend_Locale;
use Zend_Registry;
use Zend_Session_Namespace;

/**
 * Links of the mails sent from the paper management page: built from the URL of the journal (APPLICATION_URL),
 * whatever the Host header of the request. The links of the reviewer invitation are covered by
 * AdministratepaperReviewerInvitationTest.
 */
final class AdministratepaperMailLinksTest extends ControllerTestCase
{
    use RestoresStaticQueuePort;

    private const int DOCID = 64;
    private const int VID = 7;
    private const int SID = 4;
    private const int AUTHOR_UID = 999;
    private const int EDITOR_UID = 12;

    private const string FORGED_HOST = 'forged-host.example.org';
    private const string MAIL_DOMAIN = '@mail-links.example.org';

    private ?string $previousHost = null;

    private ?Zend_Controller_Router_Interface $previousRouter = null;

    private mixed $previousLocale = null;

    private mixed $previousRevalidationPort = null;

    private ?Zend_Db_Adapter_Abstract $previousCasAdapter = null;

    /** @var list<string> mails waiting to be sent before the test */
    private array $unsentMailsBefore = [];

    /** @var list<int> editors assigned to the paper */
    private array $paperEditors = [];

    /** @var array<string, string> template used instead of another one, by key */
    private array $customTemplates = [];

    private int $paperVid = 0;

    #[\Override]
    public static function setUpBeforeClass(): void
    {
        self::loadController('journal', 'AdministratepaperController');
    }

    #[\Override]
    protected function setUp(): void
    {
        $this->previousHost = $_SERVER['HTTP_HOST'] ?? null;
        $_SERVER['HTTP_HOST'] = self::FORGED_HOST;
        $this->unsentMailsBefore = self::unsentMails();

        $this->previousRevalidationPort = self::readStaticQueuePort(RevalidationService::class);
        RevalidationService::setPort(new NextRevalidationQueuePort(new BoundedRetryDispatcher(new SpyMessageBus(), new SpyEnqueueFailureStore())));

        Episciences_User::clearStaticCache();
        Episciences_User_AssignmentsManager::setCachePool(new ArrayAdapter(0, false));
        $registry = Zend_Registry::getInstance();
        $this->previousLocale = $registry->isRegistered('Zend_Locale') ? $registry->get('Zend_Locale') : null;
        $registry->set('Zend_Locale', new Zend_Locale('en_US'));
        // Restored by the base class; without languages, no mail template is found
        $registry->set('languages', ['en', 'fr']);
        Zend_Controller_Action_HelperBroker::getStaticHelper('viewRenderer')->view?->clearVars();
        // Own router: a routed request leaves its parameters in it
        $front = Zend_Controller_Front::getInstance();
        $this->previousRouter = $front->getRouter();
        $router = new Zend_Controller_Router_Rewrite();
        $front->setRouter($router);
        $router->addDefaultRoutes();

        $this->givenAccounts();
        $this->givenPaper();
        $user = $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $user->setEmail('user' . self::UID . self::MAIL_DOMAIN);
        $user->setLangueid('en');
    }

    #[\Override]
    protected function tearDown(): void
    {
        if ($this->previousHost === null) {
            unset($_SERVER['HTTP_HOST']);
        } else {
            $_SERVER['HTTP_HOST'] = $this->previousHost;
        }
        if ($this->previousRouter !== null) {
            Zend_Controller_Front::getInstance()->setRouter($this->previousRouter);
        }
        self::writeStaticQueuePort(RevalidationService::class, $this->previousRevalidationPort);
        Episciences_User::clearStaticCache();
        Episciences_User_AssignmentsManager::setCachePool(new ArrayAdapter(0, false));
        self::accountCache([]);
        (new ReflectionProperty(Ccsd_Db_Adapter_Cas::class, 'cas_adapter'))->setValue(null, $this->previousCasAdapter);
        if ($this->previousLocale !== null) {
            Zend_Registry::set('Zend_Locale', $this->previousLocale);
        } else {
            Zend_Registry::getInstance()->offsetUnset('Zend_Locale');
        }
        Zend_Controller_Action_HelperBroker::getStaticHelper('FlashMessenger')->setNamespace('success')->clearCurrentMessages();
        $this->removeMailsOfTheTest();
    }

    public function testAcceptedPaperMailLinksToTheResourcesOfTheJournal(): void
    {
        $session = new Zend_Session_Namespace('Zend_Form_Element_Hash_unique_csrf_accept_' . self::DOCID);
        $session->hash = 'token-of-the-displayed-form';

        $this->dispatch(AdministratepaperController::class, 'accept', $this->postRequest([
            'csrf_accept_' . self::DOCID => 'token-of-the-displayed-form',
            'acceptancesubject' => 'Accepted',
            'acceptancemessage' => 'Congratulations',
        ], false, ['id' => (string)self::DOCID]));

        self::assertContains(self::journalUrl('/website/public'), $this->mailLinks());
        self::assertContains(self::managementUrl(), $this->mailLinks());
    }

    public function testEditorOfTheSectionGetsTheLinkToThePaperOfTheJournal(): void
    {
        $this->dispatch(AdministratepaperController::class, 'savesection', $this->xhrPostRequest([
            'docid' => (string)self::DOCID,
            'sid' => (string)self::SID,
            'assignEditors' => '1',
        ], true));

        self::assertContains(self::managementUrl(), $this->mailLinks());
    }

    public function testAssignedEditorGetsTheLinkToThePaperOfTheJournal(): void
    {
        $result = $this->saveEditors([(string)self::EDITOR_UID]);

        self::assertSame(['result' => true], $result->json());
        self::assertContains(self::managementUrl(), $this->mailLinks());
    }

    public function testUnassignedEditorGetsTheLinkToThePaperOfTheJournal(): void
    {
        $this->paperEditors = [self::EDITOR_UID];
        $this->givenUnassignmentTemplateWithThePaperUrl();

        $result = $this->saveEditors([]);

        self::assertSame(['result' => true], $result->json());
        self::assertContains(self::managementUrl(), $this->mailLinks());
    }

    public function testReassignmentFormGetsTheLinkToThePaperOfTheJournal(): void
    {
        $this->paperVid = self::VID;

        $result = $this->dispatch(AdministratepaperController::class, 'reassign', $this->routed(
            $this->xhrPostRequest(),
            '/administratepaper/reassign/docid/' . self::DOCID
        ));

        $paper = json_decode((string)$result->view?->js_paper, true);
        self::assertIsArray($paper);
        self::assertSame(self::managementUrl(), $paper['url'] ?? null);
    }

    public function testEditorWhoHandsThePaperOverGetsTheLinkToThePaperOfTheJournal(): void
    {
        $this->paperVid = self::VID;
        $this->paperEditors = [self::UID];
        $this->givenUnassignmentTemplateWithThePaperUrl();

        $result = $this->dispatch(AdministratepaperController::class, 'savereassignment', $this->postRequest([
            'docid' => (string)self::DOCID,
            'editor' => (string)self::EDITOR_UID,
            'subject' => 'New paper',
            'body' => '<p>Please handle this paper</p>',
        ], true));

        self::assertSame(['status' => 1], $result->json());
        self::assertContains(self::managementUrl(), $this->mailLinks());
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    private static function journalUrl(string $path): string
    {
        return rtrim(APPLICATION_URL, '/') . $path;
    }

    private static function managementUrl(): string
    {
        return self::journalUrl('/administratepaper/view/id/' . self::DOCID);
    }

    /**
     * Request matched by the router on $path, as in a real dispatch: the router keeps the parameters of the path
     */
    private function routed(Zend_Controller_Request_HttpTestCase $request, string $path): Zend_Controller_Request_HttpTestCase
    {
        $request->setPathInfo($path);
        Zend_Controller_Front::getInstance()->getRouter()->route($request);

        return $request;
    }

    /**
     * Targets of the links of the mails written by the action; none of the mails holds the forged host
     *
     * @return list<string>
     */
    private function mailLinks(): array
    {
        $links = [];
        foreach ($this->db->inserts() as $insert) {
            if ($insert['table'] !== T_MAIL_LOG) {
                continue;
            }
            $body = (string)($insert['values']['CONTENT'] ?? '');
            self::assertStringNotContainsString(self::FORGED_HOST, $body);
            $dom = new DOMDocument();
            $dom->loadHTML('<?xml encoding="UTF-8"><body>' . htmlspecialchars_decode($body) . '</body>', LIBXML_NOERROR);
            foreach ($dom->getElementsByTagName('a') as $link) {
                self::assertInstanceOf(DOMElement::class, $link);
                $links[] = $link->getAttribute('href');
            }
        }

        return $links;
    }

    /**
     * @param list<string> $editors
     */
    private function saveEditors(array $editors): DispatchResult
    {
        return $this->dispatch(AdministratepaperController::class, 'saveeditors', $this->postRequest([
            'docid' => (string)self::DOCID,
            'type' => 'editors',
            'editors' => $editors,
        ], true));
    }

    /**
     * The default unassignment mail does not show the link to the paper, the one customised by a journal may:
     * the assignment mail, which shows it, stands for it
     */
    private function givenUnassignmentTemplateWithThePaperUrl(): void
    {
        $this->customTemplates = [
            Episciences_Mail_TemplatesManager::TYPE_PAPER_EDITOR_UNASSIGN => Episciences_Mail_TemplatesManager::TYPE_PAPER_EDITOR_ASSIGN,
        ];
    }

    private function givenPaper(): void
    {
        $this->givenJournal([Episciences_Review::SETTING_EDITORS_CAN_REASSIGN_ARTICLES => '1']);
        $this->db->respondTo('/FROM `REVIEW` WHERE \(CODE = /', [['RVID' => RVID, 'CODE' => 'unittests', 'NAME' => 'Unit tests', 'STATUS' => 1]]);
        $this->db->respondTo('/FROM `PAPERS`/', fn(): array => [[
            'DOCID' => self::DOCID,
            'PAPERID' => self::DOCID,
            'RVID' => RVID,
            'VID' => $this->paperVid,
            'SID' => 0,
            'UID' => self::AUTHOR_UID,
            'STATUS' => Episciences_Paper::STATUS_BEING_REVIEWED,
            'VERSION' => 1,
            'IDENTIFIER' => '1234',
            'REPOID' => 1,
            'FLAG' => 'submitted',
            'WHEN' => '2026-01-01 00:00:00',
            'SUBMISSION_DATE' => '2026-01-01 00:00:00',
            'MODIFICATION_DATE' => '2026-01-01 00:00:00',
            'PUBLICATION_DATE' => null,
            'RECORD' => '<record><metadata><oai_dc:dc xmlns:oai_dc="http://www.openarchives.org/OAI/2.0/oai_dc/" xmlns:dc="http://purl.org/dc/elements/1.1/">'
                . '<dc:title>Paper title</dc:title><dc:creator>Lovelace, Ada</dc:creator></oai_dc:dc></metadata></record>',
        ]]);
        $this->db->respondTo('/FROM `VOLUME` WHERE/', [['VID' => self::VID, 'RVID' => RVID, 'POSITION' => 1, 'BIB_REFERENCE' => null]]);
        $this->db->respondTo('/FROM `VOLUME_SETTING` WHERE/', [['SETTING' => Episciences_Volume::SETTING_SPECIAL_ISSUE, 'VALUE' => '1']]);
        $this->db->respondTo('/FROM `' . T_SECTIONS . '`/', [['SID' => self::SID, 'RVID' => RVID, 'POSITION' => 1]]);
        // Key of the default template asked for, unless the test replaces it
        $this->db->respondTo('/FROM `' . T_MAIL_TEMPLATES . '`/', function (string $sql): array {
            if (preg_match("/`KEY` = '(\\w+)'/", $sql, $matches) !== 1 || str_starts_with($matches[1], 'custom_')) {
                return [];
            }

            return [['ID' => 1, 'PARENTID' => null, 'RVID' => null, 'RVCODE' => null, 'KEY' => $this->customTemplates[$matches[1]] ?? $matches[1], 'TYPE' => 'paper']];
        });
        $this->db->respondTo('/FROM `USER` AS `u`/', [['UID' => self::EDITOR_UID, 'SCREEN_NAME' => 'Ada Lovelace', 'LASTNAME' => 'Lovelace']]);
        $this->db->respondTo('/FROM `' . T_ASSIGNMENTS . '` AS `a`/', fn(string $sql): array => $this->latestAssignmentRows($sql));
        $this->db->respondTo('/FROM `' . T_USERS . '`/', static fn(string $sql): array => preg_match("/UID (?:= |IN \\()'?(\\d+)/", $sql, $matches) === 1
            ? [[
                'UID' => (int)$matches[1],
                'uuid' => sprintf('00000000-0000-4000-8000-%012d', (int)$matches[1]),
                'LANGUEID' => 'en',
                'SCREEN_NAME' => 'Ada Lovelace',
                'IS_VALID' => 1,
            ]]
            : []);
    }

    /**
     * Editors of the section and of the volume, editors of the paper
     *
     * @return list<array<string, mixed>>
     */
    private function latestAssignmentRows(string $sql): array
    {
        if (str_contains($sql, "ROLEID = '" . Episciences_User_Assignment::ROLE_COPY_EDITOR . "'")) {
            return [];
        }
        $isPaper = str_contains($sql, "'" . Episciences_User_Assignment::ITEM_PAPER . "'");

        return array_map(static fn(int $uid): array => [
            'UID' => $uid,
            'STATUS' => Episciences_User_Assignment::STATUS_ACTIVE,
            'WHEN' => '2026-01-01 00:00:00',
            'LANGUEID' => 'en',
            'SCREEN_NAME' => 'Ada Lovelace',
        ], $isPaper ? $this->paperEditors : [self::EDITOR_UID]);
    }

    /**
     * Accounts are only found in the account cache, never in a real CAS database
     */
    private function givenAccounts(): void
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

        $accounts = [];
        foreach ([self::AUTHOR_UID, self::EDITOR_UID, self::UID] as $uid) {
            $accounts[$uid] = [
                'UID' => $uid,
                'USERNAME' => 'user' . $uid,
                'EMAIL' => 'user' . $uid . self::MAIL_DOMAIN,
                'CIV' => '',
                'FIRSTNAME' => 'Ada',
                'MIDDLENAME' => '',
                'LASTNAME' => 'Lovelace',
                'TIME_REGISTERED' => '2026-01-01 00:00:00',
                'TIME_MODIFIED' => '2026-01-01 00:00:00',
                'VALID' => 1,
            ];
        }
        self::accountCache($accounts);
    }

    /**
     * @param array<int, array<string, mixed>> $accounts accounts of the CAS database, by UID
     */
    private static function accountCache(array $accounts): void
    {
        (new ReflectionProperty(Ccsd_User_Models_UserMapper::class, '_cache'))->setValue(null, $accounts);
    }

    /**
     * @return list<string> folders of the mails waiting to be sent
     */
    private static function unsentMails(): array
    {
        $spool = EPISCIENCES_MAIL_PATH . 'unsent/';

        return is_dir($spool) ? array_values(array_diff(scandir($spool) ?: [], ['.', '..'])) : [];
    }

    /**
     * The mails written by the test are removed from the spool, other mails stay where they are
     */
    private function removeMailsOfTheTest(): void
    {
        $spool = EPISCIENCES_MAIL_PATH . 'unsent/';
        foreach (array_diff(self::unsentMails(), $this->unsentMailsBefore) as $folder) {
            $mailFile = $spool . $folder . '/mail.xml';
            if (is_file($mailFile) && str_contains((string)file_get_contents($mailFile), self::MAIL_DOMAIN)) {
                unlink($mailFile);
                rmdir($spool . $folder);
            }
        }
    }
}
