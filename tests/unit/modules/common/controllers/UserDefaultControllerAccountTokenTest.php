<?php

declare(strict_types=1);

namespace unit\modules\common\controllers;

use Ccsd_User_Models_User;
use Ccsd_User_Models_UserMapper;
use DateTimeImmutable;
use Episciences\Security\AccessLog;
use Episciences\User\Token\AccountTokenRepository;
use Episciences\User\Token\TokenPurpose;
use Episciences_User;
use Monolog\Level;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Zend_Controller_Front;
use unit\library\Episciences\User\Token\UserTokenTestDatabase;
use Zend_Controller_Request_HttpTestCase;
use Zend_Controller_Response_HttpTestCase;
use Zend_Db_Adapter_Abstract;
use Zend_Db_Adapter_Exception;
use Zend_Db_Statement_Exception;
use Zend_Db_Table_Rowset;
use Zend_View;
use unit\library\Episciences\Security\SecurityLogCaptureTrait;

require_once dirname(__DIR__, 3) . '/library/Episciences/Security/SecurityLogCaptureTrait.php';

require_once __DIR__ . '/../../../library/Episciences/User/Token/UserTokenTestDatabase.php';
require_once APPLICATION_PATH . '/modules/common/controllers/UserDefaultController.php';

/**
 * Account links of UserDefaultController (activation, lost password, password reset, lost login):
 * a token is accepted only for its purpose, until it expires and once; the lost password and lost login
 * pages answer the same whether or not an account matches.
 *
 * Tokens are kept in an in-memory SQLite user_token table; the CAS mapper and the e-mails are stubbed.
 */
final class UserDefaultControllerAccountTokenTest extends TestCase
{
    use SecurityLogCaptureTrait;

    private const UID = 42;
    private const EMAIL = 'someone@example.org';
    private const PASSWORD = 'A-long-enough-passw0rd!';

    private DateTimeImmutable $now;
    private Zend_Db_Adapter_Abstract $db;
    private AccountTokenRepository $tokens;
    /** @var MockObject&Ccsd_User_Models_UserMapper */
    private Ccsd_User_Models_UserMapper $userMapper;
    private AccountTokenTestController $controller;
    /** Current address of the account in CAS, null when the account does not exist */
    private ?string $currentEmail = self::EMAIL;
    /** Current VALID status of the account in CAS, null when the account does not exist */
    private ?int $currentValidStatus = 1;
    /** Thrown when the current address is read, when set */
    private ?\Exception $emailLookupFailure = null;

    protected function setUp(): void
    {
        if (!extension_loaded('pdo_sqlite')) {
            self::markTestSkipped('pdo_sqlite is required');
        }

        $this->now = new DateTimeImmutable('2026-10-24 10:00:00');
        $this->db = UserTokenTestDatabase::create();
        $this->tokens = new AccountTokenRepository($this->db, fn(): DateTimeImmutable => $this->now);
        $this->userMapper = $this->createMock(Ccsd_User_Models_UserMapper::class);
        $this->userMapper->method('findEmail')->willReturnCallback(function (): ?string {
            if ($this->emailLookupFailure !== null) {
                throw $this->emailLookupFailure;
            }

            return $this->currentEmail;
        });
        $this->userMapper->method('findValidStatus')->willReturnCallback(fn(): ?int => $this->currentValidStatus);

        $this->controller = new AccountTokenTestController(
            new Zend_Controller_Request_HttpTestCase(),
            new Zend_Controller_Response_HttpTestCase()
        );
        $this->controller->tokens = $this->tokens;
        $this->controller->userMapper = $this->userMapper;
        $this->controller->view = new Zend_View();
    }

    private function issue(TokenPurpose $purpose, int $uid = self::UID): string
    {
        return $this->tokens->issue($uid, self::EMAIL, $purpose);
    }

    /**
     * @template T
     * @param callable(): T $call
     * @return T
     */
    private function withoutWarnings(callable $call): mixed
    {
        set_error_handler(static fn(): bool => true, E_USER_WARNING);
        try {
            return $call();
        } finally {
            restore_error_handler();
        }
    }

    /**
     * Collects the warnings raised by a call
     * @return list<string>
     */
    private function warningsOf(callable $call): array
    {
        $warnings = [];
        set_error_handler(static function (int $level, string $message) use (&$warnings): bool {
            $warnings[] = $message;
            return true;
        }, E_USER_WARNING);
        try {
            $call();
        } finally {
            restore_error_handler();
        }

        return $warnings;
    }

    /**
     * Token repository on the same table, whose revocation fails (application database unavailable)
     */
    private function tokensFailingToRevoke(): AccountTokenRepository
    {
        $tokens = $this->getMockBuilder(AccountTokenRepository::class)
            ->setConstructorArgs([$this->db, fn(): DateTimeImmutable => $this->now])
            ->onlyMethods(['revokeAll', 'restore'])
            ->getMock();
        $tokens->method('revokeAll')->willThrowException(new Zend_Db_Statement_Exception('application database unavailable'));
        $tokens->expects(self::never())->method('restore');

        return $tokens;
    }

    // ---------------------------------------------------------------- activation

    public function testActivationTokenActivatesTheAccountOnce(): void
    {
        $this->currentValidStatus = 0;
        $token = $this->issue(TokenPurpose::ACCOUNT_ACTIVATION);

        $this->userMapper->expects(self::once())->method('activateAccountByUid')->with(self::UID);

        self::assertTrue($this->controller->activate($token));
        self::assertFalse($this->controller->activate($token), 'an activation link works only once');
    }

    /**
     * @dataProvider passwordPurposes
     */
    public function testPasswordTokenDoesNotActivateAnAccount(TokenPurpose $purpose): void
    {
        $token = $this->issue($purpose);

        $this->userMapper->expects(self::never())->method('activateAccountByUid');

        self::assertFalse($this->controller->activate($token));
    }

    public function testExpiredActivationTokenIsRefused(): void
    {
        $token = $this->issue(TokenPurpose::ACCOUNT_ACTIVATION);
        $this->now = $this->now->modify(sprintf('+%d seconds', TokenPurpose::ACCOUNT_ACTIVATION->ttlSeconds()));

        $this->userMapper->expects(self::never())->method('activateAccountByUid');

        self::assertFalse($this->controller->activate($token));
    }

    public function testFailedActivationIsReportedAndKeepsTheLink(): void
    {
        $this->currentValidStatus = 0;
        $token = $this->issue(TokenPurpose::ACCOUNT_ACTIVATION);
        $this->userMapper->method('activateAccountByUid')->willThrowException(new Zend_Db_Adapter_Exception('database unavailable'));

        self::assertFalse($this->withoutWarnings(fn(): bool => $this->controller->activate($token)));
        self::assertNotNull($this->tokens->find($token, TokenPurpose::ACCOUNT_ACTIVATION), 'the link must work again once the database is back');
    }

    public function testActivationLinkIsRevokedWhenTheAccountIsActiveDespiteAFailure(): void
    {
        $this->currentValidStatus = 0;
        $token = $this->issue(TokenPurpose::ACCOUNT_ACTIVATION);
        $this->userMapper->method('activateAccountByUid')->willThrowException(new Zend_Db_Adapter_Exception('FTP quota failure'));
        $this->userMapper->method('isActive')->with(self::UID)->willReturn(true);

        self::assertFalse($this->withoutWarnings(fn(): bool => $this->controller->activate($token)));
        self::assertNull($this->tokens->find($token, TokenPurpose::ACCOUNT_ACTIVATION));
    }

    public function testActivationIsReportedAsDoneWhenItsLinksCannotBeRevoked(): void
    {
        $this->currentValidStatus = 0;
        $token = $this->issue(TokenPurpose::ACCOUNT_ACTIVATION);
        $this->userMapper->expects(self::once())->method('activateAccountByUid')->with(self::UID);
        $this->controller->tokens = $this->tokensFailingToRevoke();

        $activated = null;
        $warnings = $this->warningsOf(function () use ($token, &$activated): void {
            $activated = $this->controller->activate($token);
        });

        self::assertTrue($activated);
        self::assertCount(1, $warnings);
    }

    public function testActivationLinkOfAnActiveAccountIsRevokedWithoutWarningNorLog(): void
    {
        $token = $this->issue(TokenPurpose::ACCOUNT_ACTIVATION);
        $this->currentValidStatus = 1;
        $this->userMapper->expects(self::never())->method('activateAccountByUid');

        self::assertSame([], $this->warningsOf(fn(): bool => $this->controller->activate($token)));
        self::assertNull($this->tokens->find($token, TokenPurpose::ACCOUNT_ACTIVATION));
        self::assertSame([], $this->loggedEvents('reason', 'level'));
    }

    /**
     * @return iterable<string, array{?int}>
     */
    public static function refusedActivationStatusProvider(): iterable
    {
        yield 'status 3' => [3];
        yield 'status 4' => [4];
        yield 'missing' => [null];
    }

    /**
     * @dataProvider refusedActivationStatusProvider
     */
    public function testActivationLinkOfARefusedAccountStatusIsLoggedAndRevoked(?int $status): void
    {
        $token = $this->issue(TokenPurpose::ACCOUNT_ACTIVATION);
        $this->currentValidStatus = $status;
        $this->userMapper->expects(self::never())->method('activateAccountByUid');

        $activated = null;
        self::assertSame([], $this->warningsOf(function () use ($token, &$activated): void {
            $activated = $this->controller->activate($token);
        }));
        self::assertFalse($activated);
        self::assertNull($this->tokens->find($token, TokenPurpose::ACCOUNT_ACTIVATION));
        self::assertSame(
            [[AccessLog::TOKEN_INVALID, 'account_status', Level::Warning->getName()]],
            $this->loggedEvents('reason', 'level')
        );
        self::assertSame(TokenPurpose::ACCOUNT_ACTIVATION->value, $this->securityLogRecords()[0]->context['purpose']);
    }

    public function testActivationLinkSentToAFormerAddressIsRefused(): void
    {
        $token = $this->issue(TokenPurpose::ACCOUNT_ACTIVATION);
        $this->currentEmail = 'new-address@example.org';

        $this->userMapper->expects(self::never())->method('activateAccountByUid');

        self::assertFalse($this->controller->activate($token));
    }

    public function testInvalidActivationLinkShowsTheErrorPageWithoutLeakingTheToken(): void
    {
        $this->controller->getRequest()->setParam('token', str_repeat('a', 64));

        $this->controller->activateAction();

        self::assertSame(['error/error.phtml'], $this->controller->renderedScripts);
        $headers = array_column($this->controller->getResponse()->getHeaders(), 'value', 'name');
        self::assertSame('no-referrer', $headers['Referrer-Policy']);
        self::assertSame('no-store', $headers['Cache-Control']);
    }

    // ---------------------------------------------------------------- security log

    public function testValidActivationLinkIsNotLogged(): void
    {
        $this->currentValidStatus = 0;
        $this->controller->activate($this->issue(TokenPurpose::ACCOUNT_ACTIVATION));

        self::assertSame([], $this->loggedEvents('reason', 'level'));
    }

    public function testRefusedActivationLinkIsLoggedAsANotice(): void
    {
        $this->controller->activate(str_repeat('a', 64));

        self::assertSame(
            [[AccessLog::TOKEN_INVALID, 'account_activation_link', Level::Notice->getName()]],
            $this->loggedEvents('reason', 'level')
        );
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function missingTokens(): iterable
    {
        yield 'no token' => [null];
        yield 'empty token' => [''];
        yield 'array token' => [['a']];
    }

    /**
     * A link without token is broken, not an attempt
     * @dataProvider missingTokens
     */
    public function testActivationLinkWithoutTokenIsNotLogged(mixed $token): void
    {
        self::assertFalse($this->controller->activate($token));
        self::assertSame([], $this->loggedEvents('reason', 'level'));
    }

    public function testActivationLinkSentToAFormerAddressIsLoggedAsAWarning(): void
    {
        $token = $this->issue(TokenPurpose::ACCOUNT_ACTIVATION);
        $this->currentEmail = 'new-address@example.org';

        $this->controller->activate($token);

        self::assertSame(
            [[AccessLog::TOKEN_INVALID, 'not_current_address', Level::Warning->getName()]],
            $this->loggedEvents('reason', 'level')
        );
        $context = $this->securityLogRecords()[0]->context;
        self::assertSame(self::UID, $context['account_uid']);
        self::assertSame(TokenPurpose::ACCOUNT_ACTIVATION->value, $context['purpose']);
    }

    public function testValidPasswordLinkIsShownWithoutBeingLogged(): void
    {
        self::assertNotNull($this->controller->findPassword($this->issue(TokenPurpose::PASSWORD_RESET)));
        self::assertSame([], $this->loggedEvents('reason', 'level'));
    }

    public function testRefusedPasswordLinkIsLoggedAsANotice(): void
    {
        // An activation link cannot open the password page
        self::assertNull($this->controller->findPassword($this->issue(TokenPurpose::ACCOUNT_ACTIVATION)));

        self::assertSame(
            [[AccessLog::TOKEN_INVALID, 'password_reset_link', Level::Notice->getName()]],
            $this->loggedEvents('reason', 'level')
        );
    }

    /**
     * @dataProvider missingTokens
     */
    public function testPasswordLinkWithoutTokenIsNotLogged(mixed $token): void
    {
        self::assertNull($this->controller->findPassword($token));
        self::assertSame([], $this->loggedEvents('reason', 'level'));
    }

    /**
     * @dataProvider passwordPurposes
     */
    public function testPasswordLinkOfADeletedAccountIsLoggedAsAWarning(TokenPurpose $purpose): void
    {
        $token = $this->issue($purpose);
        $this->currentEmail = null;

        self::assertNull($this->controller->findPassword($token));
        self::assertSame(
            [[AccessLog::TOKEN_INVALID, 'not_current_address', Level::Warning->getName()]],
            $this->loggedEvents('reason', 'level')
        );
        self::assertSame($purpose->value, $this->securityLogRecords()[0]->context['purpose']);
    }

    // ---------------------------------------------------------------- password reset

    /**
     * @return iterable<string, array{TokenPurpose}>
     */
    public static function passwordPurposes(): iterable
    {
        yield 'lost password' => [TokenPurpose::PASSWORD_RESET];
        yield 'account created by an editor' => [TokenPurpose::ACCOUNT_SETUP];
    }

    /**
     * @dataProvider passwordPurposes
     */
    public function testPasswordTokenSetsThePasswordOnce(TokenPurpose $purpose): void
    {
        $token = $this->issue($purpose);

        $this->userMapper->expects(self::once())->method('savePassword')->with(self::callback(
            static fn(Ccsd_User_Models_User $user): bool => $user->getUid() === self::UID
                && $user->getPassword() !== self::PASSWORD
        ))->willReturn(1);

        self::assertTrue($this->controller->resetPassword($token, self::PASSWORD));
        self::assertFalse($this->controller->resetPassword($token, self::PASSWORD), 'a password link works only once');
    }

    public function testSetupLinkActivatesTheAccountOnceThePasswordIsWritten(): void
    {
        $token = $this->issue(TokenPurpose::ACCOUNT_SETUP);
        $calls = [];
        $this->currentValidStatus = 0;
        $this->userMapper->method('savePassword')->willReturnCallback(static function () use (&$calls): int {
            $calls[] = 'password';
            return 1;
        });
        $this->userMapper->expects(self::once())->method('activateAccountByUid')->with(self::UID)
            ->willReturnCallback(static function () use (&$calls): void {
                $calls[] = 'activation';
            });

        self::assertTrue($this->controller->resetPassword($token, self::PASSWORD));
        self::assertSame(['password', 'activation'], $calls, 'a password set by whoever created the account never works on the active account');
    }

    public function testSetupLinkOfAnActiveAccountOnlySetsThePassword(): void
    {
        $token = $this->issue(TokenPurpose::ACCOUNT_SETUP);
        $this->currentValidStatus = 1;
        $this->userMapper->method('savePassword')->willReturn(1);
        $this->userMapper->expects(self::never())->method('activateAccountByUid');

        self::assertTrue($this->controller->resetPassword($token, self::PASSWORD));
    }

    public function testLostPasswordLinkNeverActivatesAnAccount(): void
    {
        $token = $this->issue(TokenPurpose::PASSWORD_RESET);
        $this->currentValidStatus = 0;
        $this->userMapper->expects(self::never())->method('savePassword');
        $this->userMapper->expects(self::never())->method('activateAccountByUid');

        self::assertFalse($this->controller->resetPassword($token, self::PASSWORD));
    }

    /**
     * @return iterable<string, array{TokenPurpose, ?int}>
     */
    public static function disallowedStatusForPasswordTokenProvider(): iterable
    {
        yield 'reset link on pending account' => [TokenPurpose::PASSWORD_RESET, 0];
        yield 'reset link on status 3 account' => [TokenPurpose::PASSWORD_RESET, 3];
        yield 'reset link on status 4 account' => [TokenPurpose::PASSWORD_RESET, 4];
        yield 'reset link on missing account' => [TokenPurpose::PASSWORD_RESET, null];
        yield 'setup link on status 3 account' => [TokenPurpose::ACCOUNT_SETUP, 3];
        yield 'setup link on status 4 account' => [TokenPurpose::ACCOUNT_SETUP, 4];
        yield 'setup link on missing account' => [TokenPurpose::ACCOUNT_SETUP, null];
    }

    /**
     * @dataProvider disallowedStatusForPasswordTokenProvider
     */
    public function testPasswordLinkIsRefusedWhenAccountStatusDoesNotAllowIt(TokenPurpose $purpose, ?int $status): void
    {
        $token = $this->issue($purpose);
        $this->currentValidStatus = $status;
        $this->userMapper->expects(self::never())->method('savePassword');
        $this->userMapper->expects(self::never())->method('activateAccountByUid');

        self::assertNull($this->controller->findPassword($token));
        self::assertFalse($this->controller->resetPassword($token, self::PASSWORD));
    }

    /**
     * @return iterable<string, array{\Exception}>
     */
    public static function activationFailureProvider(): iterable
    {
        yield 'database error' => [new Zend_Db_Adapter_Exception('database unavailable')];
        yield 'non-database error (e.g. FTP quota)' => [new \RuntimeException('FTP quota failed')];
    }

    /**
     * @dataProvider activationFailureProvider
     */
    public function testSetupLinkStillWorksWhenTheAccountCouldNotBeActivated(\Exception $failure): void
    {
        $token = $this->issue(TokenPurpose::ACCOUNT_SETUP);
        $this->currentValidStatus = 0;
        $this->userMapper->method('savePassword')->willReturn(1);
        $this->userMapper->method('activateAccountByUid')->willThrowException($failure);

        self::assertFalse($this->withoutWarnings(fn(): bool => $this->controller->resetPassword($token, self::PASSWORD)));
        self::assertNotNull($this->tokens->find($token, TokenPurpose::ACCOUNT_SETUP), 'the link must work again once the database is back');
    }

    public function testAccountActivatedWithASetupLinkLosesItsActivationLinks(): void
    {
        $activation = $this->issue(TokenPurpose::ACCOUNT_ACTIVATION);
        $setup = $this->issue(TokenPurpose::ACCOUNT_SETUP);
        $this->currentValidStatus = 0;
        $this->userMapper->method('savePassword')->willReturn(1);

        self::assertTrue($this->controller->resetPassword($setup, self::PASSWORD));

        self::assertNull($this->tokens->find($activation, TokenPurpose::ACCOUNT_ACTIVATION));
    }

    /**
     * @return iterable<string, array{TokenPurpose, int, bool}>
     */
    public static function passwordPageProvider(): iterable
    {
        yield 'setup link of an account not activated' => [TokenPurpose::ACCOUNT_SETUP, 0, true];
        yield 'setup link of an active account' => [TokenPurpose::ACCOUNT_SETUP, 1, false];
        yield 'lost password link' => [TokenPurpose::PASSWORD_RESET, 1, false];
    }

    /**
     * @dataProvider passwordPageProvider
     */
    public function testPasswordPageReadsAsAnActivationOnlyWhenItActivatesTheAccount(TokenPurpose $purpose, int $status, bool $expected): void
    {
        $this->currentValidStatus = $status;
        $token = $this->controller->findPassword($this->issue($purpose), $accountStatus);

        self::assertNotNull($token);
        self::assertSame($status, $accountStatus);
        self::assertSame($expected, $this->controller->activates($token, $accountStatus));
    }

    public function testPasswordPageReadsTheAccountStatusOnce(): void
    {
        $reads = 0;
        $userMapper = $this->createMock(Ccsd_User_Models_UserMapper::class);
        $userMapper->method('findEmail')->willReturn(self::EMAIL);
        $userMapper->method('findValidStatus')->willReturnCallback(static function () use (&$reads): int {
            $reads++;
            return 0;
        });
        $this->controller->userMapper = $userMapper;
        $this->controller->getRequest()->setParam('token', $this->issue(TokenPurpose::ACCOUNT_SETUP));

        $this->controller->resetpasswordAction();

        self::assertSame(1, $reads);
        self::assertTrue($this->controller->view->activatesAccount);
    }

    /**
     * @dataProvider nonPendingStatusProvider
     */
    public function testRefusedPasswordLinkExposesNoAccountStatus(?int $status): void
    {
        $this->currentValidStatus = $status;
        $accountStatus = 1;

        self::assertNull($this->controller->findPassword($this->issue(TokenPurpose::PASSWORD_RESET), $accountStatus));
        self::assertNull($accountStatus);
    }

    /**
     * @return iterable<string, array{?int}>
     */
    public static function nonPendingStatusProvider(): iterable
    {
        yield 'pending' => [0];
        yield 'status 3' => [3];
        yield 'status 4' => [4];
        yield 'missing' => [null];
    }

    /**
     * @param array<string, mixed> $vars
     * @return array{html: string, pageTitle: string}
     */
    private function renderPasswordPage(array $vars): array
    {
        // The url() view helper needs a router holding the default route
        $router = Zend_Controller_Front::getInstance()->getRouter();
        if (!$router->hasRoute('default')) {
            $router->addDefaultRoutes();
        }

        $view = new Zend_View();
        $view->setScriptPath(APPLICATION_PATH . '/modules/common/views/scripts/');
        $view->addHelperPath(dirname(APPLICATION_PATH) . '/library/Episciences/View/Helper', 'Episciences_View_Helper_');
        $view->assign($vars);

        $html = $view->render('user/resetpassword.phtml');

        return [
            'html' => $html,
            'pageTitle' => (string)$view->layout()->pageTitle,
        ];
    }

    public function testActivationPageSaysTheAccountIsActivatedWithThePasswordChosen(): void
    {
        $page = $this->renderPasswordPage(['activatesAccount' => true]);
        self::assertSame('Activation de votre compte', $page['pageTitle']);
        self::assertStringContainsString("Choisissez le mot de passe de votre compte pour l'activer.", $page['html']);

        $done = $this->renderPasswordPage(['activatesAccount' => true, 'resultMessage' => Ccsd_User_Models_User::ACCOUNT_RESET_PASSWORD_SUCCESS]);
        self::assertStringContainsString('Votre compte est activé : vous pouvez vous connecter avec ce mot de passe.', $done['html']);
        self::assertStringNotContainsString('Choisissez le mot de passe', $done['html']);
    }

    public function testPasswordPageOfALostPasswordIsUnchanged(): void
    {
        $page = $this->renderPasswordPage(['activatesAccount' => false, 'resultMessage' => Ccsd_User_Models_User::ACCOUNT_RESET_PASSWORD_SUCCESS]);

        self::assertSame('Changement de votre mot de passe', $page['pageTitle']);
        self::assertStringContainsString('Votre mot de passe a bien été changé', $page['html']);
        self::assertStringNotContainsString('Activation de votre compte', $page['html']);
    }

    public function testActivationTokenCannotSetAPassword(): void
    {
        $token = $this->issue(TokenPurpose::ACCOUNT_ACTIVATION);

        $this->userMapper->expects(self::never())->method('savePassword');

        self::assertFalse($this->controller->resetPassword($token, self::PASSWORD));
    }

    public function testExpiredPasswordTokenIsRefused(): void
    {
        $token = $this->issue(TokenPurpose::PASSWORD_RESET);
        $this->now = $this->now->modify(sprintf('+%d seconds', TokenPurpose::PASSWORD_RESET->ttlSeconds()));

        $this->userMapper->expects(self::never())->method('savePassword');

        self::assertFalse($this->controller->resetPassword($token, self::PASSWORD));
    }

    public function testPasswordChangeRevokesTheOtherPasswordLinksOfTheAccount(): void
    {
        $setup = $this->issue(TokenPurpose::ACCOUNT_SETUP);
        $reset = $this->issue(TokenPurpose::PASSWORD_RESET);
        $otherAccount = $this->issue(TokenPurpose::PASSWORD_RESET, self::UID + 1);
        $this->userMapper->method('savePassword')->willReturn(1);

        self::assertTrue($this->controller->resetPassword($reset, self::PASSWORD));

        self::assertNull($this->tokens->find($setup, TokenPurpose::ACCOUNT_SETUP));
        self::assertNotNull($this->tokens->find($otherAccount, TokenPurpose::PASSWORD_RESET));
    }

    /**
     * The notice of an e-mail change request advises to change the password if the request was not made by the
     * account owner: doing so must stop the pending change
     */
    public function testPasswordResetCancelsAPendingEmailChange(): void
    {
        $emailChange = $this->tokens->issue(self::UID, 'new@example.org', TokenPurpose::EMAIL_CHANGE);
        $cancel = $this->tokens->issue(self::UID, self::EMAIL, TokenPurpose::EMAIL_CHANGE_CANCEL);
        $reset = $this->issue(TokenPurpose::PASSWORD_RESET);
        $this->userMapper->method('savePassword')->willReturn(1);

        self::assertTrue($this->controller->resetPassword($reset, self::PASSWORD));

        self::assertNull($this->tokens->find($emailChange, TokenPurpose::EMAIL_CHANGE));
        self::assertNull($this->tokens->find($cancel, TokenPurpose::EMAIL_CHANGE_CANCEL));
    }

    public function testPasswordChangedFromTheProfileCancelsAPendingEmailChange(): void
    {
        $emailChange = $this->tokens->issue(self::UID, 'new@example.org', TokenPurpose::EMAIL_CHANGE);
        $otherAccount = $this->tokens->issue(self::UID + 1, 'other@example.org', TokenPurpose::EMAIL_CHANGE);
        $this->userMapper->expects(self::once())->method('savePassword')->willReturn(1);

        self::assertTrue($this->controller->changePassword(self::UID, self::PASSWORD));

        self::assertNull($this->tokens->find($emailChange, TokenPurpose::EMAIL_CHANGE));
        self::assertNotNull($this->tokens->find($otherAccount, TokenPurpose::EMAIL_CHANGE));
    }

    public function testThePasswordPageNamesTheAccountAndRefusesItsIdentifiersAsPassword(): void
    {
        $this->userMapper->method('findUsername')->willReturn('jdoe');
        $request = $this->controller->getRequest();
        self::assertInstanceOf(Zend_Controller_Request_HttpTestCase::class, $request);
        $request->setParam('token', $this->issue(TokenPurpose::PASSWORD_RESET));

        $this->controller->resetpasswordAction();

        self::assertSame('jdoe', $this->controller->view->username);
        $form = $this->controller->view->form;
        self::assertInstanceOf(\Ccsd_User_Form_Accountresetpassword::class, $form);
        self::assertSame('jdoe', $form->getElement(\Ccsd_User_Form_Accountresetpassword::USERNAME)?->getValue());
        $password = $form->getElement('PASSWORD');
        self::assertNotNull($password);
        self::assertFalse($password->isValid('JDOE', ['PASSWORD' => 'JDOE']), 'the login is refused, whatever its case');
        self::assertFalse($password->isValid(self::EMAIL . ' ', []), 'the e-mail address is refused');
        self::assertTrue($password->isValid(self::PASSWORD, []));
    }

    public function testTheAccountIsToldThatItsPasswordWasResetWithALink(): void
    {
        $this->userMapper->method('savePassword')->willReturn(1);

        self::assertTrue($this->controller->resetPassword($this->issue(TokenPurpose::PASSWORD_RESET), self::PASSWORD));

        self::assertSame([self::UID], $this->controller->passwordChangeNotices);
    }

    public function testTheFirstPasswordOfASetupLinkIsNotReportedAsAChange(): void
    {
        $this->userMapper->method('savePassword')->willReturn(1);
        $this->currentValidStatus = 0;

        self::assertTrue($this->controller->resetPassword($this->issue(TokenPurpose::ACCOUNT_SETUP), self::PASSWORD));

        self::assertSame([], $this->controller->passwordChangeNotices);
    }

    public function testASetupLinkUsedOnAnActiveAccountIsReportedAsAChange(): void
    {
        $this->userMapper->method('savePassword')->willReturn(1);
        $this->currentValidStatus = 1;

        self::assertTrue($this->controller->resetPassword($this->issue(TokenPurpose::ACCOUNT_SETUP), self::PASSWORD));

        self::assertSame([self::UID], $this->controller->passwordChangeNotices);
    }

    public function testTheAccountIsToldThatItsPasswordWasChangedFromTheProfile(): void
    {
        $this->userMapper->method('savePassword')->willReturn(1);

        self::assertTrue($this->controller->changePassword(self::UID, self::PASSWORD));

        self::assertSame([self::UID], $this->controller->passwordChangeNotices);
    }

    public function testAPasswordThatWasNotChangedIsNotReported(): void
    {
        $this->userMapper->method('savePassword')->willReturn(0);

        self::assertFalse($this->controller->resetPassword($this->issue(TokenPurpose::PASSWORD_RESET), self::PASSWORD));
        self::assertFalse($this->controller->changePassword(self::UID, self::PASSWORD));

        self::assertSame([], $this->controller->passwordChangeNotices);
    }

    public function testPasswordLinkOfAnAccountThatNoLongerExistsReportsAFailure(): void
    {
        $token = $this->issue(TokenPurpose::PASSWORD_RESET);
        $this->userMapper->method('savePassword')->willReturn(0);

        self::assertFalse($this->controller->resetPassword($token, self::PASSWORD));
    }

    public function testPasswordLinkStillWorksWhenThePasswordCouldNotBeWritten(): void
    {
        $token = $this->issue(TokenPurpose::PASSWORD_RESET);
        $this->userMapper->method('savePassword')->willReturnOnConsecutiveCalls(
            self::throwException(new Zend_Db_Adapter_Exception('database unavailable')),
            1
        );

        self::assertFalse($this->withoutWarnings(fn(): bool => $this->controller->resetPassword($token, self::PASSWORD)));
        self::assertTrue($this->controller->resetPassword($token, self::PASSWORD), 'the link must work again once the database is back');
    }

    public function testPasswordLinkSentToAFormerAddressIsRefused(): void
    {
        $token = $this->issue(TokenPurpose::PASSWORD_RESET);
        $this->currentEmail = 'new-address@example.org';

        $this->userMapper->expects(self::never())->method('savePassword');

        self::assertFalse($this->controller->resetPassword($token, self::PASSWORD));
        self::assertNull($this->tokens->find($token, TokenPurpose::PASSWORD_RESET), 'the link is not put back');
    }

    public function testPasswordLinkOfADeletedAccountIsRefused(): void
    {
        $token = $this->issue(TokenPurpose::PASSWORD_RESET);
        $this->currentEmail = null;

        $this->userMapper->expects(self::never())->method('savePassword');

        self::assertFalse($this->controller->resetPassword($token, self::PASSWORD));
    }

    public function testAddressIsComparedIgnoringCaseAndSurroundingSpaces(): void
    {
        $token = $this->issue(TokenPurpose::PASSWORD_RESET);
        $this->currentEmail = ' SomeOne@Example.org ';
        $this->userMapper->method('savePassword')->willReturn(1);

        self::assertTrue($this->controller->resetPassword($token, self::PASSWORD));
    }

    public function testPasswordLinkStillWorksWhenTheAddressCouldNotBeChecked(): void
    {
        $token = $this->issue(TokenPurpose::PASSWORD_RESET);
        $this->emailLookupFailure = new Zend_Db_Adapter_Exception('database unavailable');

        $this->userMapper->expects(self::never())->method('savePassword');

        self::assertFalse($this->withoutWarnings(fn(): bool => $this->controller->resetPassword($token, self::PASSWORD)));
        self::assertNotNull($this->tokens->find($token, TokenPurpose::PASSWORD_RESET), 'the link must work again once the database is back');
    }

    public function testPasswordResetIsReportedAsDoneWhenTheLinksCannotBeRevoked(): void
    {
        $token = $this->issue(TokenPurpose::PASSWORD_RESET);
        $this->userMapper->expects(self::once())->method('savePassword')->willReturn(1);
        $this->controller->tokens = $this->tokensFailingToRevoke();

        $reset = null;
        $warnings = $this->warningsOf(function () use ($token, &$reset): void {
            $reset = $this->controller->resetPassword($token, self::PASSWORD);
        });

        self::assertTrue($reset);
        self::assertCount(1, $warnings);
        self::assertNull($this->tokens->find($token, TokenPurpose::PASSWORD_RESET), 'the consumed link is not put back');
    }

    public function testPasswordChangedFromTheProfileRevokesThePasswordLinksOfTheAccount(): void
    {
        $setup = $this->issue(TokenPurpose::ACCOUNT_SETUP);
        $reset = $this->issue(TokenPurpose::PASSWORD_RESET);
        $otherAccount = $this->issue(TokenPurpose::PASSWORD_RESET, self::UID + 1);
        $this->userMapper->expects(self::once())->method('savePassword')->willReturn(1);

        self::assertTrue($this->controller->changePassword(self::UID, self::PASSWORD));

        self::assertNull($this->tokens->find($setup, TokenPurpose::ACCOUNT_SETUP));
        self::assertNull($this->tokens->find($reset, TokenPurpose::PASSWORD_RESET));
        self::assertNotNull($this->tokens->find($otherAccount, TokenPurpose::PASSWORD_RESET));
    }

    public function testPasswordChangedFromTheProfileIsReportedAsDoneWhenTheLinksCannotBeRevoked(): void
    {
        $this->userMapper->expects(self::once())->method('savePassword')->willReturn(1);
        $this->controller->tokens = $this->tokensFailingToRevoke();

        $changed = null;
        $warnings = $this->warningsOf(function () use (&$changed): void {
            $changed = $this->controller->changePassword(self::UID, self::PASSWORD);
        });

        self::assertTrue($changed);
        self::assertCount(1, $warnings);
    }

    public function testFailedPasswordChangeKeepsThePasswordLinks(): void
    {
        $reset = $this->issue(TokenPurpose::PASSWORD_RESET);
        $this->userMapper->method('savePassword')->willReturn(0);

        self::assertFalse($this->controller->changePassword(self::UID, self::PASSWORD));
        self::assertNotNull($this->tokens->find($reset, TokenPurpose::PASSWORD_RESET));
    }

    public function testEmailChangeRevokesAllTheLinksOfTheAccount(): void
    {
        $links = array_map(fn(TokenPurpose $purpose): array => [$purpose, $this->issue($purpose)], TokenPurpose::cases());
        $otherAccount = $this->issue(TokenPurpose::PASSWORD_RESET, self::UID + 1);

        $this->controller->revokeLinks(self::UID);

        foreach ($links as [$purpose, $token]) {
            self::assertNull($this->tokens->find($token, $purpose), $purpose->value);
        }
        self::assertNotNull($this->tokens->find($otherAccount, TokenPurpose::PASSWORD_RESET));
    }

    public function testEmailChangeIsNotInterruptedWhenTheLinksCannotBeRevoked(): void
    {
        $this->controller->tokens = $this->tokensFailingToRevoke();

        $warnings = $this->warningsOf(fn() => $this->controller->revokeLinks(self::UID));

        self::assertCount(1, $warnings);
    }

    // ---------------------------------------------------------------- lost password / lost login

    /**
     * @param array<string, mixed>|null $account
     */
    private function lostPasswordFor(?array $account): mixed
    {
        $this->userMapper->method('findByUsernameIncludingInactive')->with('jdoe')->willReturn($account);
        $this->controller->lostPassword('jdoe');

        return $this->controller->view->resultMessage;
    }

    public function testLostPasswordOfAnActiveAccountSendsAPasswordLink(): void
    {
        $message = $this->lostPasswordFor(['UID' => self::UID, 'USERNAME' => 'jdoe', 'EMAIL' => self::EMAIL, 'VALID' => 1]);

        self::assertSame(Ccsd_User_Models_User::ACCOUNT_VALID_USERNAME, $message);
        self::assertCount(1, $this->controller->sentMails);
        self::assertSame('password reset', $this->controller->sentMails[0][0]);
        self::assertSame(self::UID, (int)$this->controller->sentMails[0][1]->getUid());
    }

    public function testLostPasswordOfAnEpisciencesAccountNotActivatedSendsANewActivationLink(): void
    {
        $this->controller->episciencesUids = [self::UID];

        $message = $this->lostPasswordFor(['UID' => self::UID, 'USERNAME' => 'jdoe', 'EMAIL' => self::EMAIL, 'VALID' => '0']);

        self::assertSame(Ccsd_User_Models_User::ACCOUNT_VALID_USERNAME, $message);
        self::assertSame(['activation'], array_column($this->controller->sentMails, 0));
    }

    public function testLostPasswordOfAnInactiveAccountOfAnotherApplicationSendsNothingButAnswersTheSame(): void
    {
        $this->controller->episciencesUids = [];

        $message = $this->lostPasswordFor(['UID' => self::UID, 'USERNAME' => 'jdoe', 'EMAIL' => self::EMAIL, 'VALID' => '0']);

        self::assertSame(Ccsd_User_Models_User::ACCOUNT_VALID_USERNAME, $message);
        self::assertSame([], $this->controller->sentMails);
    }

    /**
     * @dataProvider otherAccountStatusProvider
     */
    public function testLostPasswordIgnoresAccountsWithOtherValidationStatuses(int $valid): void
    {
        $this->controller->episciencesUids = [self::UID];

        $message = $this->lostPasswordFor(['UID' => self::UID, 'USERNAME' => 'jdoe', 'EMAIL' => self::EMAIL, 'VALID' => $valid]);

        self::assertSame(Ccsd_User_Models_User::ACCOUNT_VALID_USERNAME, $message);
        self::assertSame([], $this->controller->sentMails);
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function otherAccountStatusProvider(): iterable
    {
        yield 'status 3' => [3];
        yield 'status 4' => [4];
    }

    /**
     * @dataProvider accountStates
     */
    public function testLostPasswordAnswersTheSameWhenTheEmailFails(int $valid): void
    {
        $this->controller->episciencesUids = [self::UID];
        $this->controller->mailFailure = new \Zend_Mail_Exception('SMTP unavailable');

        $message = $this->withoutWarnings(
            fn(): mixed => $this->lostPasswordFor(['UID' => self::UID, 'USERNAME' => 'jdoe', 'EMAIL' => self::EMAIL, 'VALID' => $valid])
        );

        self::assertSame(Ccsd_User_Models_User::ACCOUNT_VALID_USERNAME, $message);
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function accountStates(): iterable
    {
        yield 'active account' => [1];
        yield 'account not activated' => [0];
    }

    public function testLostPasswordOfAnUnknownUsernameSendsNothingButAnswersTheSame(): void
    {
        $message = $this->lostPasswordFor(null);

        self::assertSame(Ccsd_User_Models_User::ACCOUNT_VALID_USERNAME, $message);
        self::assertSame([], $this->controller->sentMails);
    }

    public function testLostLoginOfAKnownAddressSendsTheUsernames(): void
    {
        $this->userMapper->method('findLoginByEmail')->with(self::EMAIL)
            ->willReturn(new Zend_Db_Table_Rowset(['data' => [['USERNAME' => 'jdoe', 'VALID' => 1]]]));

        $this->controller->lostLogin(self::EMAIL);

        self::assertSame(Ccsd_User_Models_User::ACCOUNT_LOST_LOGIN_FOUND, $this->controller->view->resultMessage);
        self::assertSame(['lost login'], array_column($this->controller->sentMails, 0));
        self::assertSame(self::EMAIL, $this->controller->sentMails[0][1]->getEmail());
    }

    public function testLostLoginAnswersTheSameWhenTheEmailFails(): void
    {
        $this->userMapper->method('findLoginByEmail')->with(self::EMAIL)
            ->willReturn(new Zend_Db_Table_Rowset(['data' => [['USERNAME' => 'jdoe', 'VALID' => 1]]]));
        $this->controller->mailFailure = new Zend_Db_Statement_Exception('mail log unavailable');

        $warnings = $this->warningsOf(fn() => $this->controller->lostLogin(self::EMAIL));

        self::assertSame(Ccsd_User_Models_User::ACCOUNT_LOST_LOGIN_FOUND, $this->controller->view->resultMessage);
        self::assertCount(1, $warnings);
    }

    public function testLostLoginOfAnUnknownAddressSendsNothingButAnswersTheSame(): void
    {
        $this->userMapper->method('findLoginByEmail')->willReturn(new Zend_Db_Table_Rowset(['data' => []]));

        $this->controller->lostLogin(self::EMAIL);

        self::assertSame(Ccsd_User_Models_User::ACCOUNT_LOST_LOGIN_FOUND, $this->controller->view->resultMessage);
        self::assertSame([], $this->controller->sentMails);
    }
}

/**
 * UserDefaultController with stubbed collaborators: tokens in SQLite, CAS mapper mocked, e-mails and rendering recorded
 */
final class AccountTokenTestController extends \UserDefaultController
{
    public AccountTokenRepository $tokens;
    public Ccsd_User_Models_UserMapper $userMapper;
    /** @var list<array{string, Episciences_User}> */
    public array $sentMails = [];
    /** @var list<string> */
    public array $renderedScripts = [];
    /** @var list<int> UIDs of the accounts having their data in the application database */
    public array $episciencesUids = [];
    /** Thrown by the e-mail stubs when set */
    public ?\Exception $mailFailure = null;
    /** @var list<int> UIDs of the accounts told that their password has been changed */
    public array $passwordChangeNotices = [];

    protected function getAccountTokenRepository(): AccountTokenRepository
    {
        return $this->tokens;
    }

    protected function getUserMapper(): Ccsd_User_Models_UserMapper
    {
        return $this->userMapper;
    }

    protected function loadUser(array $account): Episciences_User
    {
        return new Episciences_User($account);
    }

    protected function isEpisciencesAccount(int $uid): bool
    {
        return in_array($uid, $this->episciencesUids, true);
    }

    protected function sendActivationEmail(Episciences_User $user): void
    {
        $this->recordMail('activation', $user);
    }

    protected function sendPasswordResetEmail(Episciences_User $user): void
    {
        $this->recordMail('password reset', $user);
    }

    private function recordMail(string $type, Episciences_User $user): void
    {
        if ($this->mailFailure !== null) {
            throw $this->mailFailure;
        }

        $this->sentMails[] = [$type, $user];
    }

    protected function notifyPasswordChanged(int $uid): void
    {
        $this->passwordChangeNotices[] = $uid;
    }

    protected function sendLostLoginEmail(Episciences_User $user, array $userLogins): void
    {
        $this->recordMail('lost login', $user);
    }

    public function renderScript($script, $name = null): void
    {
        $this->renderedScripts[] = $script;
    }

    public function activate(mixed $token): bool
    {
        return $this->activateAccountWithToken($token);
    }

    public function findPassword(mixed $token, ?int &$accountStatus = null): ?\Episciences\User\Token\AccountToken
    {
        return $this->findPasswordToken($token, $accountStatus);
    }

    public function activates(\Episciences\User\Token\AccountToken $accountToken, int $accountStatus): bool
    {
        return $this->activatesAccount($accountToken, $accountStatus);
    }

    public function resetPassword(mixed $token, string $password): bool
    {
        return $this->resetPasswordWithToken($token, $password);
    }

    public function changePassword(int $uid, string $password): bool
    {
        return $this->saveNewPassword($uid, $password);
    }

    public function revokeLinks(int $uid): void
    {
        $this->revokeAccountLinks($uid);
    }

    public function lostPassword(string $username): void
    {
        $this->processLostPasswordRequest($username);
    }

    public function lostLogin(string $email): void
    {
        $this->processLostLoginRequest($email);
    }
}
