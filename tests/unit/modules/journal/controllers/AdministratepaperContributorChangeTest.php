<?php

declare(strict_types=1);

namespace unit\modules\journal\controllers;

use AdministratepaperController;
use Ccsd_Db_Adapter_Cas;
use Ccsd_User_Models_UserMapper;
use Episciences\Security\AccessLog;
use Episciences_Acl;
use Episciences_Paper;
use Episciences_User_AssignmentsManager;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionProperty;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use unit\library\Episciences\Security\SecurityLogCaptureTrait;
use unit\modules\ControllerTestCase;
use unit\modules\support\DispatchResult;
use unit\modules\support\RecordingDbAdapter;
use Zend_Controller_Front;
use Zend_Db_Adapter_Abstract;
use Zend_Locale;
use Zend_Registry;

require_once dirname(__DIR__, 3) . '/library/Episciences/Security/SecurityLogCaptureTrait.php';

/**
 * Contributor of a paper changed by the administrators and the chief editors (changecontributor):
 * a paper of the current journal they may manage, given to an existing account.
 */
final class AdministratepaperContributorChangeTest extends ControllerTestCase
{
    use SecurityLogCaptureTrait;

    private const int DOCID = 12;
    private const int SUBMITTER_UID = 99;
    private const int NEW_CONTRIBUTOR_UID = 77;

    private int $paperRvid = RVID;

    private mixed $previousLocale = null;

    private ?Zend_Db_Adapter_Abstract $previousCasAdapter = null;

    #[\Override]
    public static function setUpBeforeClass(): void
    {
        self::loadController('journal', 'AdministratepaperController');
    }

    #[\Override]
    protected function setUp(): void
    {
        $registry = Zend_Registry::getInstance();
        $this->previousLocale = $registry->isRegistered('Zend_Locale') ? $registry->get('Zend_Locale') : null;
        $registry->set('Zend_Locale', new Zend_Locale('en_US'));
        Episciences_User_AssignmentsManager::setCachePool(new ArrayAdapter(0, false));
        $router = Zend_Controller_Front::getInstance()->getRouter();
        if (!$router->hasRoute('default')) {
            $router->addDefaultRoutes();
        }
        $this->givenJournal();
        $this->db->respondTo('/FROM `REVIEW` WHERE \(CODE = /', [['RVID' => RVID, 'CODE' => 'unittests', 'NAME' => 'Unit tests', 'STATUS' => 1]]);
        // A paper of another journal is not found in the current journal
        $this->db->respondTo('/FROM `PAPERS`/', fn(string $sql): array => $this->paperRvid !== RVID && preg_match("/RVID = '?" . RVID . "\\b/", $sql) === 1 ? [] : [[
            'DOCID' => self::DOCID,
            'PAPERID' => self::DOCID,
            'RVID' => $this->paperRvid,
            'VID' => 0,
            'SID' => 0,
            'UID' => self::SUBMITTER_UID,
            'STATUS' => Episciences_Paper::STATUS_SUBMITTED,
            'VERSION' => 1,
            'IDENTIFIER' => '0123.45678',
            'REPOID' => 2,
            'FLAG' => 'submitted',
            'WHEN' => '2026-01-01 00:00:00',
            'SUBMISSION_DATE' => '2026-01-01 00:00:00',
            'MODIFICATION_DATE' => '2026-01-01 00:00:00',
            'RECORD' => '<record><metadata><oai_dc:dc xmlns:oai_dc="http://www.openarchives.org/OAI/2.0/oai_dc/" xmlns:dc="http://purl.org/dc/elements/1.1/">'
                . '<dc:title>Paper title</dc:title><dc:creator>Lovelace, Ada</dc:creator></oai_dc:dc></metadata></record>',
        ]]);
        $this->db->respondTo('/FROM `' . T_MAIL_TEMPLATES . '`/', static fn(string $sql): array => preg_match("/`KEY` = '([a-z_]+)'/", $sql, $key) === 1 && !str_starts_with($key[1], 'custom_')
            ? [['ID' => 1, 'PARENTID' => null, 'RVID' => null, 'RVCODE' => null, 'KEY' => $key[1], 'TYPE' => 0]]
            : []);
        $this->logInAs([Episciences_Acl::ROLE_ADMIN]);

        // Accounts are only found in the account cache, never in a real CAS database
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
            self::SUBMITTER_UID => self::account(self::SUBMITTER_UID, 'Former', 'Contributor'),
            self::NEW_CONTRIBUTOR_UID => self::account(self::NEW_CONTRIBUTOR_UID, 'Ada', 'Lovelace'),
        ]);
    }

    #[\Override]
    protected function tearDown(): void
    {
        Episciences_User_AssignmentsManager::setCachePool(new ArrayAdapter(0, false));
        self::accountCache([]);
        (new ReflectionProperty(Ccsd_Db_Adapter_Cas::class, 'cas_adapter'))->setValue(null, $this->previousCasAdapter);
        if ($this->previousLocale !== null) {
            Zend_Registry::set('Zend_Locale', $this->previousLocale);
        } else {
            Zend_Registry::getInstance()->offsetUnset('Zend_Locale');
        }
    }

    /**
     * @return array<string, mixed>
     */
    private static function account(int $uid, string $firstName, string $lastName): array
    {
        return [
            'UID' => $uid,
            'USERNAME' => strtolower($firstName . $lastName),
            'EMAIL' => strtolower($firstName) . '@example.org',
            'CIV' => '',
            'FIRSTNAME' => $firstName,
            'MIDDLENAME' => '',
            'LASTNAME' => $lastName,
            'TIME_REGISTERED' => '2026-01-01 00:00:00',
            'TIME_MODIFIED' => '2026-01-01 00:00:00',
            'VALID' => 1,
        ];
    }

    /**
     * @param array<int, array<string, mixed>> $accounts accounts of the CAS database, by UID
     */
    private static function accountCache(array $accounts): void
    {
        (new ReflectionProperty(Ccsd_User_Models_UserMapper::class, '_cache'))->setValue(null, $accounts);
    }

    /**
     * @param array<string, mixed> $post
     */
    private function changeContributor(array $post = []): DispatchResult
    {
        return $this->dispatch(
            AdministratepaperController::class,
            'changecontributor',
            $this->xhrPostRequest($post + [
                'docId' => (string)self::DOCID,
                'new_contributor_uid' => (string)self::NEW_CONTRIBUTOR_UID,
                'add_as_coauthor' => '0',
            ], true)
        );
    }

    /**
     * @return list<array<string, mixed>> updates of the papers
     */
    private function paperUpdates(): array
    {
        return array_values(array_filter($this->db->updates(), static fn(array $update): bool => $update['table'] === T_PAPERS));
    }

    /**
     * @return array<string, mixed> flash messages, by namespace
     */
    private static function flashMessages(): array
    {
        $messages = $_SESSION['FlashMessenger'] ?? [];

        return is_array($messages) ? array_filter($messages) : [];
    }

    private function assertRefusedWith(DispatchResult $result, int $httpCode, string $error): void
    {
        self::assertSame($httpCode, $result->statusCode());
        self::assertSame(['success' => false, 'error' => $error], $result->json());
        self::assertNull($result->redirectUrl());
        self::assertSame([], self::flashMessages());
        self::assertSame([], $this->paperUpdates());
        self::assertSame([], $this->db->inserts());
    }

    public function testAdministratorGivesThePaperToAnotherAccount(): void
    {
        $result = $this->changeContributor();

        $json = $result->json();
        self::assertIsArray($json);
        self::assertTrue($json['success']);
        $updates = $this->paperUpdates();
        self::assertCount(1, $updates);
        self::assertSame(self::NEW_CONTRIBUTOR_UID, $updates[0]['values']['UID']);
        self::assertSame(['PAPERID = ?' => self::DOCID], $updates[0]['where']);
    }

    public function testContributorIsChangedByTheAdministratorsAndTheChiefEditorsOnly(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);

        $result = $this->changeContributor();

        $this->assertRefusedWith($result, 403, 'Permission denied');
    }

    public function testContributorOfAPaperOfAnotherJournalIsAnsweredAsUnknown(): void
    {
        $this->paperRvid = RVID + 1;

        $result = $this->changeContributor();

        $this->assertRefusedWith($result, 404, 'Le document demandé n’existe pas.');
        self::assertSame([[AccessLog::NOT_FOUND_MASKED, 'paper_not_in_journal']], $this->loggedEvents());
    }

    public function testContributorOfAnOwnSubmissionIsKept(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_ADMIN], self::SUBMITTER_UID);

        $result = $this->changeContributor();

        $this->assertRefusedWith($result, 403, 'Vous ne pouvez pas modifier un article que vous avez vous-même déposé.');
        self::assertSame([[AccessLog::HTTP_FORBIDDEN, 'own_submission']], $this->loggedEvents());
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function unusableUids(): iterable
    {
        yield 'list of uids' => [[(string)self::NEW_CONTRIBUTOR_UID]];
        yield 'zero' => ['0'];
        yield 'text' => ['ada'];
    }

    #[DataProvider('unusableUids')]
    public function testNewContributorIsDesignatedByAnId(mixed $uid): void
    {
        $result = $this->changeContributor(['new_contributor_uid' => $uid]);

        $this->assertRefusedWith($result, 400, 'New contributor not found');
    }

    public function testNewContributorIsAnExistingAccount(): void
    {
        $result = $this->changeContributor(['new_contributor_uid' => (string)(self::NEW_CONTRIBUTOR_UID + 1)]);

        $this->assertRefusedWith($result, 200, 'New contributor not found');
    }
}
