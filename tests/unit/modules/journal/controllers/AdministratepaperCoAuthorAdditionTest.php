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
use Zend_Controller_Action_HelperBroker;
use Zend_Db_Adapter_Abstract;
use Zend_Locale;
use Zend_Registry;

require_once dirname(__DIR__, 3) . '/library/Episciences/Security/SecurityLogCaptureTrait.php';

/**
 * Co-author added from the paper management page (addcoauthor): an existing account, which is neither the
 * contributor nor already a co-author of the paper.
 */
final class AdministratepaperCoAuthorAdditionTest extends ControllerTestCase
{
    use SecurityLogCaptureTrait;

    private const int DOCID = 12;
    private const int CONTRIBUTOR_UID = 99;
    private const int ACCOUNT_UID = 77;
    private const int CO_AUTHOR_UID = 14;
    private const int UNKNOWN_UID = 404;
    private const int CAS_ACCOUNT_UID = 55;
    private const string PAPER_PAGE = '/administratepaper/view?id=12';

    private ?Zend_Db_Adapter_Abstract $previousCasAdapter = null;

    private int $paperRvid = RVID;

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
        $this->givenJournal();
        // A paper of another journal is not found in the current journal
        $this->db->respondTo('/FROM `PAPERS`/', fn(string $sql): array => $this->paperRvid !== RVID && preg_match("/RVID = '?" . RVID . "\\b/", $sql) === 1 ? [] : [[
            'DOCID' => self::DOCID,
            'PAPERID' => self::DOCID,
            'RVID' => $this->paperRvid,
            'VID' => 0,
            'SID' => 0,
            'UID' => self::CONTRIBUTOR_UID,
            'STATUS' => Episciences_Paper::STATUS_SUBMITTED,
            'VERSION' => 1,
            'IDENTIFIER' => '0123.45678',
            'REPOID' => 2,
            'FLAG' => 'submitted',
            'WHEN' => '2026-01-01 00:00:00',
            'SUBMISSION_DATE' => '2026-01-01 00:00:00',
            'MODIFICATION_DATE' => '2026-01-01 00:00:00',
        ]]);
        // Every account but the unknown one and the CAS one has local data and a role in the journal
        $this->db->respondTo('/FROM `' . preg_quote(T_USERS, '/') . '`/', static fn(string $sql): array => self::isOutsideTheJournal($sql)
            ? []
            : [['uuid' => '00000000-0000-4000-8000-000000000001', 'nombre' => 1]]);
        $this->db->respondTo('/FROM `' . preg_quote(T_USER_ROLES, '/') . '`/', static fn(string $sql): array => self::isOutsideTheJournal($sql)
            ? []
            : [['ROLEID' => Episciences_Acl::ROLE_MEMBER]]);
        // The co-author of the paper
        $this->db->respondTo('/FROM `' . preg_quote(T_ASSIGNMENTS, '/') . '`/', static fn(string $sql): array => str_contains($sql, "ROLEID = '" . Episciences_Acl::ROLE_CO_AUTHOR . "'")
            && preg_match("/UID = '?" . self::CO_AUTHOR_UID . "\\b/", $sql) === 1
            ? [[
                'ID' => 40, 'RVID' => RVID, 'ITEM' => 'paper', 'ITEMID' => self::DOCID, 'UID' => self::CO_AUTHOR_UID, 'TMP_USER' => 0,
                'ROLEID' => Episciences_Acl::ROLE_CO_AUTHOR, 'STATUS' => 'active', 'WHEN' => '2026-01-01 00:00:00',
            ]]
            : []);

        // The unknown account is not in the CAS database either
        $casDb = new RecordingDbAdapter();
        $casDb->respondTo('/^DESCRIBE `T_UTILISATEURS`/', array_map(
            static fn(string $column): array => ['Field' => $column, 'Type' => 'varchar(255)', 'Null' => 'YES', 'Key' => $column === 'UID' ? 'PRI' : '', 'Default' => null, 'Extra' => ''],
            ['UID', 'USERNAME', 'EMAIL', 'CIV', 'FIRSTNAME', 'MIDDLENAME', 'LASTNAME', 'TIME_REGISTERED', 'TIME_MODIFIED', 'VALID']
        ));
        $property = new ReflectionProperty(Ccsd_Db_Adapter_Cas::class, 'cas_adapter');
        $previous = $property->getValue();
        $this->previousCasAdapter = $previous instanceof Zend_Db_Adapter_Abstract ? $previous : null;
        $property->setValue(null, $casDb);
        // The CAS account, without local data nor role in the journal
        (new ReflectionProperty(Ccsd_User_Models_UserMapper::class, '_cache'))->setValue(null, [self::CAS_ACCOUNT_UID => [
            'UID' => self::CAS_ACCOUNT_UID,
            'USERNAME' => 'alovelace',
            'EMAIL' => 'ada@example.org',
            'CIV' => '',
            'FIRSTNAME' => 'Ada',
            'MIDDLENAME' => '',
            'LASTNAME' => 'Lovelace',
            'TIME_REGISTERED' => '2026-01-01 00:00:00',
            'TIME_MODIFIED' => '2026-01-01 00:00:00',
            'VALID' => 1,
        ]]);

        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $this->captureSecurityLog();
        // The view is rendered, as at the start of a request
        $viewRenderer = Zend_Controller_Action_HelperBroker::getStaticHelper('viewRenderer');
        $this->previousNoRender = $viewRenderer->getNoRender();
        $viewRenderer->setNoRender(false);
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->releaseSecurityLog();
        Episciences_User_AssignmentsManager::setCachePool(new ArrayAdapter(0, false));
        (new ReflectionProperty(Ccsd_Db_Adapter_Cas::class, 'cas_adapter'))->setValue(null, $this->previousCasAdapter);
        $_SESSION['FlashMessenger'] = [];
        (new ReflectionProperty(Ccsd_User_Models_UserMapper::class, '_cache'))->setValue(null, []);
        Zend_Controller_Action_HelperBroker::getStaticHelper('viewRenderer')->setNoRender($this->previousNoRender);
    }

    /**
     * Whether the query reads the local data or the roles of the unknown account or of the CAS account
     */
    private static function isOutsideTheJournal(string $sql): bool
    {
        return preg_match("/UID`? = '?(" . self::UNKNOWN_UID . '|' . self::CAS_ACCOUNT_UID . ")\\b/", $sql) === 1;
    }

    private function addCoAuthor(mixed $uid, mixed $docId = self::DOCID): DispatchResult
    {
        return $this->dispatch(
            AdministratepaperController::class,
            'addcoauthor',
            $this->postRequest(['selectedUserId' => $uid, 'docId' => $docId], true)
        );
    }

    /**
     * @return list<string> messages of the namespace
     */
    private static function flashMessages(string $namespace): array
    {
        $messages = $_SESSION['FlashMessenger'][$namespace] ?? [];

        return is_array($messages) ? array_values($messages) : [];
    }

    /**
     * @return list<int> users given a co-author assignment
     */
    private function addedCoAuthors(): array
    {
        $uids = [];
        foreach ($this->db->inserts() as $insert) {
            if ($insert['table'] === T_ASSIGNMENTS) {
                $uids[] = (int)$insert['values']['UID'];
            }
        }

        return $uids;
    }

    private function assertRefusedWith(DispatchResult $result, string $message, string $reason): void
    {
        self::assertSame(self::PAPER_PAGE, $result->redirectUrl());
        self::assertSame([$message], self::flashMessages('error'));
        self::assertSame([], $this->db->inserts());
        self::assertSame([], $this->db->updates());
        self::assertSame([[AccessLog::ACCESS_REDIRECTED, $reason]], $this->loggedEvents());
    }

    public function testExistingAccountIsAddedAsCoAuthor(): void
    {
        $result = $this->addCoAuthor((string)self::ACCOUNT_UID);

        self::assertSame(self::PAPER_PAGE, $result->redirectUrl());
        self::assertSame([self::ACCOUNT_UID], $this->addedCoAuthors());
        self::assertSame(['Utilisateur ajouté en tant que co-auteur'], self::flashMessages('success'));
        self::assertSame([], $this->loggedEvents());
    }

    public function testUnknownAccountIsNotAdded(): void
    {
        $result = $this->addCoAuthor((string)self::UNKNOWN_UID);

        $this->assertRefusedWith($result, "Ce compte n'existe pas.", 'co_author_account_unknown');
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function valuesThatAreNotAnAccount(): iterable
    {
        yield 'no account selected' => ['0'];
        yield 'list of ids' => [[(string)self::ACCOUNT_UID]];
        yield 'text' => ['abc'];
        yield 'negative id' => ['-77'];
    }

    #[DataProvider('valuesThatAreNotAnAccount')]
    public function testValueThatIsNotAnAccountIsNotAdded(mixed $uid): void
    {
        $result = $this->addCoAuthor($uid);

        $this->assertRefusedWith($result, "Ce compte n'existe pas.", 'co_author_account_unknown');
    }

    public function testContributorIsNotAddedAsCoAuthor(): void
    {
        $result = $this->addCoAuthor((string)self::CONTRIBUTOR_UID);

        $this->assertRefusedWith($result, 'Cette personne ne peut pas être ajoutée aux co-auteurs de cet article.', 'co_author_not_eligible');
    }

    public function testCoAuthorIsNotAddedTwice(): void
    {
        $result = $this->addCoAuthor((string)self::CO_AUTHOR_UID);

        $this->assertRefusedWith($result, "L'utilisateur est déjà co-auteur de ce document", 'co_author_already_added');
    }

    public function testCasAccountWithoutRoleInTheJournalIsAddedAsCoAuthor(): void
    {
        // The local account is created in the language of the page
        $registry = Zend_Registry::getInstance();
        $previousLocale = $registry->isRegistered('Zend_Locale') ? $registry->get('Zend_Locale') : null;
        $registry->set('Zend_Locale', new Zend_Locale('en_US'));
        try {
            $result = $this->addCoAuthor((string)self::CAS_ACCOUNT_UID);
        } finally {
            if ($previousLocale !== null) {
                $registry->set('Zend_Locale', $previousLocale);
            } else {
                $registry->offsetUnset('Zend_Locale');
            }
        }

        self::assertSame(self::PAPER_PAGE, $result->redirectUrl());
        self::assertSame([], self::flashMessages('error'));
        self::assertSame([self::CAS_ACCOUNT_UID], $this->addedCoAuthors());
        self::assertContains(T_USERS, array_column($this->db->inserts(), 'table'), 'a local account is created from the CAS account');
        self::assertSame([], $this->loggedEvents());
    }

    public function testCoAuthorFormIsSentByPostOnly(): void
    {
        $result = $this->dispatch(AdministratepaperController::class, 'addcoauthor', $this->getRequest(['selectedUserId' => (string)self::ACCOUNT_UID, 'docId' => (string)self::DOCID]));

        self::assertSame(405, $result->statusCode());
        self::assertNull($result->redirectUrl());
        self::assertTrue(Zend_Controller_Action_HelperBroker::getStaticHelper('viewRenderer')->getNoRender());
        self::assertSame([], $this->db->inserts());
    }

    public function testCoAuthorsAreAddedByTheEditorialTeamOnly(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_REVIEWER]);

        $result = $this->addCoAuthor((string)self::ACCOUNT_UID);

        self::assertSame(403, $result->statusCode());
        self::assertNull($result->redirectUrl());
        self::assertTrue(Zend_Controller_Action_HelperBroker::getStaticHelper('viewRenderer')->getNoRender());
        self::assertSame([], $this->db->inserts());
    }

    /**
     * A paper of another journal gets the same answer as an unknown paper
     */
    public function testPaperOfAnotherJournalIsAnsweredAsAnUnknownPaper(): void
    {
        $this->paperRvid = RVID + 1;

        $result = $this->addCoAuthor((string)self::ACCOUNT_UID);

        self::assertSame('/administratepaper/list', $result->redirectUrl());
        self::assertSame([], $this->db->inserts());
        self::assertSame([[AccessLog::NOT_FOUND_MASKED, 'paper_not_in_journal']], $this->loggedEvents());
    }
}
