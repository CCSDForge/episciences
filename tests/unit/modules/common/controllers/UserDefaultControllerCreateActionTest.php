<?php

declare(strict_types=1);

namespace unit\modules\common\controllers;

use Ccsd_Db_Adapter_Cas;
use Ccsd_User_Models_UserMapper;
use Ccsd_View_Helper_Message;
use Episciences\Security\AccessLog;
use Episciences_Acl;
use Episciences_Csrf_Helper;
use Episciences_User_Form_Create;
use unit\library\Episciences\Security\SecurityLogCaptureTrait;
use unit\modules\ControllerTestCase;
use unit\modules\support\DispatchResult;
use unit\modules\support\RecordingDbAdapter;
use UserDefaultController;
use Zend_Controller_Action_Helper_FlashMessenger;
use Zend_Controller_Action_HelperBroker;
use Zend_Controller_Front;
use Zend_Controller_Request_HttpTestCase;
use Zend_Db_Adapter_Abstract;
use Zend_Locale;
use Zend_Registry;

require_once dirname(__DIR__, 4) . '/unit/library/Episciences/Security/SecurityLogCaptureTrait.php';

/**
 * Account creation page: visitors register with the full form, user managers (secretaries, editors)
 * also add an account of the CCSD directory to the journal from the user list.
 */
final class UserDefaultControllerCreateActionTest extends ControllerTestCase
{
    use SecurityLogCaptureTrait;

    private const int DIRECTORY_UID = 5;

    private RecordingDbAdapter $casDb;

    private ?Zend_Db_Adapter_Abstract $previousCasAdapter = null;

    #[\Override]
    public static function setUpBeforeClass(): void
    {
        self::loadController('common', 'UserDefaultController');
    }

    #[\Override]
    protected function setUp(): void
    {
        $this->casDb = new RecordingDbAdapter();
        $this->casDb->respondTo('/^DESCRIBE `T_UTILISATEURS`/', array_map(
            static fn(string $column): array => ['Field' => $column, 'Type' => 'varchar(255)', 'Null' => 'YES', 'Key' => $column === 'UID' ? 'PRI' : '', 'Default' => null, 'Extra' => ''],
            ['UID', 'USERNAME', 'EMAIL', 'CIV', 'FIRSTNAME', 'MIDDLENAME', 'LASTNAME', 'TIME_REGISTERED', 'TIME_MODIFIED', 'VALID']
        ));
        $this->previousCasAdapter = self::casAdapter($this->casDb);
        self::accountCache([]);
        // Language of the saved accounts
        Zend_Registry::set('Zend_Locale', new Zend_Locale('en'));
        Zend_Controller_Action_HelperBroker::getStaticHelper('viewRenderer')->view?->clearVars();
        $router = Zend_Controller_Front::getInstance()->getRouter();
        if (!$router->hasRoute('default')) {
            $router->addDefaultRoutes();
        }
        $this->flashMessages(Ccsd_View_Helper_Message::MSG_ERROR);
        $this->flashMessages('success');
    }

    #[\Override]
    protected function tearDown(): void
    {
        self::accountCache([]);
        self::casAdapter($this->previousCasAdapter);
    }

    private static function casAdapter(?Zend_Db_Adapter_Abstract $adapter): ?Zend_Db_Adapter_Abstract
    {
        $property = new \ReflectionProperty(Ccsd_Db_Adapter_Cas::class, 'cas_adapter');
        $previous = $property->getValue();
        $property->setValue(null, $adapter);

        return $previous instanceof Zend_Db_Adapter_Abstract ? $previous : null;
    }

    /**
     * @param array<int, array<string, mixed>> $accounts directory accounts by UID
     */
    private static function accountCache(array $accounts): void
    {
        (new \ReflectionProperty(Ccsd_User_Models_UserMapper::class, '_cache'))->setValue(null, $accounts);
    }

    /**
     * @return list<string>
     */
    private function flashMessages(string $namespace): array
    {
        /** @var Zend_Controller_Action_Helper_FlashMessenger $messenger */
        $messenger = Zend_Controller_Action_HelperBroker::getStaticHelper('FlashMessenger');
        $messages = array_values(array_merge(
            $messenger->getMessages($namespace),
            $messenger->getCurrentMessages($namespace)
        ));
        $messenger->clearMessages($namespace);
        $messenger->clearCurrentMessages($namespace);

        /** @var list<string> $messages */
        return $messages;
    }

    private function create(Zend_Controller_Request_HttpTestCase $request): DispatchResult
    {
        return $this->dispatch(UserDefaultController::class, 'create', $request);
    }

    private function assertNoAccountWritten(): void
    {
        self::assertSame([], $this->db->inserts());
        self::assertSame([], $this->db->updates());
        self::assertSame([], $this->casDb->inserts());
        self::assertSame([], $this->casDb->updates());
    }

    private function assertDirectoryNotRead(): void
    {
        $directoryReads = array_filter(
            $this->casDb->queries(),
            static fn(array $query): bool => !str_starts_with($query['sql'], 'DESCRIBE')
        );
        self::assertSame([], array_values($directoryReads));
    }

    private function assertCreationFormShown(DispatchResult $result): void
    {
        self::assertFalse($result->stopped);
        self::assertSame(200, $result->statusCode());
        self::assertNotNull($result->view);
        self::assertInstanceOf(Episciences_User_Form_Create::class, $result->view->form);
    }

    public function testAccountImportRequiresUserManagementRole(): void
    {
        $result = $this->create($this->postRequest(['selectedUserId' => (string)self::DIRECTORY_UID], true));

        self::assertTrue($result->stopped);
        self::assertStringEndsWith('/error/deny', (string)$result->redirectUrl());
        self::assertSame([[AccessLog::ACL_DENIED, 'user_management_role_required']], $this->loggedEvents());
        $this->assertDirectoryNotRead();
        $this->assertNoAccountWritten();
    }

    public function testLoggedMemberKeepsTheirOwnAccountOnly(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_MEMBER]);

        $this->create($this->postRequest(['selectedUserId' => (string)self::DIRECTORY_UID], true));

        $this->assertDirectoryNotRead();
        $this->assertNoAccountWritten();
    }

    /**
     * @return array<string, array{array<string, string>}>
     */
    public static function requestWithoutValidTokenProvider(): array
    {
        return [
            'no token' => [[]],
            'other token' => [['csrf_token' => 'not-the-session-token']],
        ];
    }

    /**
     * @dataProvider requestWithoutValidTokenProvider
     * @param array<string, string> $token
     */
    public function testAccountImportRequiresRequestToken(array $token): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);

        $result = $this->create($this->postRequest(['selectedUserId' => (string)self::DIRECTORY_UID] + $token));

        self::assertTrue($result->stopped);
        self::assertStringEndsWith('/user/list', (string)$result->redirectUrl());
        self::assertSame(
            [Zend_Registry::get('Zend_Translate')->translate(Episciences_Csrf_Helper::EXPIRED_REQUEST_TOKEN_MESSAGE)],
            $this->flashMessages(Ccsd_View_Helper_Message::MSG_ERROR)
        );
        $this->assertDirectoryNotRead();
        $this->assertNoAccountWritten();
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function invalidIdentifierProvider(): array
    {
        return [
            'negative' => ['-1'],
            'not a number' => ['abc'],
            'decimal' => ['1.5'],
            'list' => [['5']],
        ];
    }

    /**
     * @dataProvider invalidIdentifierProvider
     */
    public function testAccountImportRequiresPositiveIdentifier(mixed $selectedUserId): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);

        $result = $this->create($this->postRequest(['selectedUserId' => $selectedUserId], true));

        self::assertTrue($result->stopped);
        self::assertStringEndsWith('/user/list', (string)$result->redirectUrl());
        self::assertCount(1, $this->flashMessages(Ccsd_View_Helper_Message::MSG_ERROR));
        $this->assertDirectoryNotRead();
        $this->assertNoAccountWritten();
    }

    public function testAccountImportRequiresAnExistingDirectoryAccount(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);

        $result = $this->create($this->postRequest(['selectedUserId' => (string)self::DIRECTORY_UID], true));

        self::assertTrue($result->stopped);
        self::assertStringEndsWith('/user/list', (string)$result->redirectUrl());
        self::assertCount(1, $this->flashMessages(Ccsd_View_Helper_Message::MSG_ERROR));
        self::assertSame([], $this->flashMessages('success'));
        $this->assertNoAccountWritten();
    }

    private static function givenDirectoryAccount(): void
    {
        self::accountCache([self::DIRECTORY_UID => [
            'UID' => self::DIRECTORY_UID,
            'USERNAME' => 'alovelace',
            'EMAIL' => 'ada@example.org',
            'CIV' => '',
            'FIRSTNAME' => 'Ada',
            'MIDDLENAME' => '',
            'LASTNAME' => 'Lovelace & Byron',
            'TIME_REGISTERED' => '2026-01-01 00:00:00',
            'TIME_MODIFIED' => '2026-01-01 00:00:00',
            'VALID' => 1,
        ]]);
    }

    public function testAccountAlreadyInTheJournalIsNotAddedAgain(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        self::givenDirectoryAccount();
        $this->db->respondTo('/FROM `' . preg_quote(T_USERS, '/') . '`/', [['uuid' => '00000000-0000-4000-8000-000000000001', 'nombre' => 1]]);
        $this->db->respondTo('/FROM `' . preg_quote(T_USER_ROLES, '/') . '`/', [['ROLEID' => Episciences_Acl::ROLE_MEMBER]]);

        $result = $this->create($this->postRequest(['selectedUserId' => (string)self::DIRECTORY_UID], true));

        self::assertTrue($result->stopped);
        self::assertStringEndsWith('/user/list', (string)$result->redirectUrl());
        self::assertSame(['Cet utilisateur possède déjà un compte Episciences'], $this->flashMessages(Ccsd_View_Helper_Message::MSG_ERROR));
        self::assertSame([], $this->flashMessages('success'));
        $this->assertNoAccountWritten();
    }

    public function testDirectoryAccountIsAddedToTheJournal(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        self::givenDirectoryAccount();

        $result = $this->create($this->postRequest(['selectedUserId' => (string)self::DIRECTORY_UID], true));

        self::assertTrue($result->stopped);
        self::assertStringEndsWith('/user/list', (string)$result->redirectUrl());
        $success = $this->flashMessages('success');
        self::assertCount(1, $success);
        self::assertStringContainsString('Ada Lovelace &amp; Byron', $success[0]);
        self::assertNotSame([], $this->db->inserts());
    }

    /**
     * @return array<string, array{array<string, string>}>
     */
    public static function noSelectionProvider(): array
    {
        return [
            'zero' => [['selectedUserId' => '0']],
            'empty' => [['selectedUserId' => '']],
            'missing' => [[]],
        ];
    }

    /**
     * @dataProvider noSelectionProvider
     * @param array<string, string> $post
     */
    public function testNoSelectionOpensTheCreationForm(array $post): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);

        $result = $this->create($this->postRequest($post + ['autocompletedUserSelection' => 'Ada Lovelace'], true));

        $this->assertCreationFormShown($result);
        self::assertSame([], $this->loggedEvents());
        $this->assertDirectoryNotRead();
        $this->assertNoAccountWritten();
    }

    /**
     * @dataProvider noSelectionProvider
     * @param array<string, string> $post
     */
    public function testVisitorGetsTheRegistrationForm(array $post): void
    {
        $result = $this->create($this->postRequest($post));

        $this->assertCreationFormShown($result);
        self::assertSame([], $this->loggedEvents());
        $this->assertNoAccountWritten();
    }

    public function testVisitorGetsTheRegistrationFormOnFirstVisit(): void
    {
        $result = $this->create($this->getRequest());

        $this->assertCreationFormShown($result);
        self::assertSame([], $this->loggedEvents());
    }

    public function testUserListFormPostsTheRequestToken(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        // Assets of the page, set by the application configuration
        if (!defined('VENDOR_JQUERY_UI_THEME_CSS')) {
            define('VENDOR_JQUERY_UI_THEME_CSS', '');
        }

        $result = $this->dispatch(UserDefaultController::class, 'list', $this->getRequest());

        self::assertNotNull($result->view);
        $form = $result->view->autocomplete;
        self::assertInstanceOf(\Zend_Form::class, $form);
        $token = $form->getElement('csrf_token');
        self::assertInstanceOf(\Zend_Form_Element::class, $token);
        self::assertSame($this->requestToken(), $token->getValue());
    }
}
