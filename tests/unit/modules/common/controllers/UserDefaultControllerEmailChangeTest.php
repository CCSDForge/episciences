<?php

declare(strict_types=1);

namespace unit\modules\common\controllers;

use DateTimeImmutable;
use Episciences\User\EmailChangeMailer;
use Episciences\User\EmailChangeService;
use Episciences\User\Token\AccountTokenRepository;
use Episciences_User;
use unit\library\Episciences\User\InMemoryAccounts;
use unit\library\Episciences\User\Token\UserTokenTestDatabase;
use unit\modules\ControllerTestCase;
use Zend_Controller_Action_Helper_ViewRenderer;
use Zend_Controller_Action_HelperBroker;
use Zend_Form;
use Zend_View;

require_once __DIR__ . '/../../../library/Episciences/User/Token/UserTokenTestDatabase.php';
require_once __DIR__ . '/../../../library/Episciences/User/InMemoryAccounts.php';
require_once APPLICATION_PATH . '/modules/common/controllers/UserDefaultController.php';

/**
 * UserDefaultController: the owner of an account confirms a new e-mail address from the link sent to it.
 * Opening the link only shows a button; the address changes on its submission, with a valid form token.
 */
final class UserDefaultControllerEmailChangeTest extends ControllerTestCase
{
    private const OWNER_UID = 42;
    private const CURRENT = 'current@example.org';
    private const NEW = 'new@example.org';

    private ?AccountTokenRepository $tokens = null;
    private ?InMemoryAccounts $accounts = null;
    /** @var list<string> addresses e-mails were sent to */
    private array $sentTo = [];
    private ?\Zend_View_Interface $previousView = null;

    protected function setUp(): void
    {
        if (!extension_loaded('pdo_sqlite')) {
            self::markTestSkipped('pdo_sqlite is required');
        }

        $this->tokens = new AccountTokenRepository(UserTokenTestDatabase::create(), static fn(): DateTimeImmutable => new DateTimeImmutable('2026-11-28 10:00:00'));
        $this->accounts = new InMemoryAccounts();
        $this->accounts->add(self::OWNER_UID, self::CURRENT);
        EmailChangeTestController::$accounts = $this->accounts;
        EmailChangeTestController::$service = new EmailChangeService(
            $this->tokens,
            new EmailChangeMailer('support@example.org', function (Episciences_User $recipient): bool {
                $this->sentTo[] = (string)$recipient->getEmail();
                return true;
            }),
            $this->accounts,
            static fn(string $action, string $token): string => 'https://example.org/user/' . $action . '/token/' . $token
        );

        // the controller needs a view; the previous one is put back for the other tests
        $viewRenderer = Zend_Controller_Action_HelperBroker::getStaticHelper('ViewRenderer');
        self::assertInstanceOf(Zend_Controller_Action_Helper_ViewRenderer::class, $viewRenderer);
        $this->previousView = $viewRenderer->view;
        $viewRenderer->setView(new Zend_View());
    }

    protected function tearDown(): void
    {
        EmailChangeTestController::$service = null;
        EmailChangeTestController::$lastView = null;
        EmailChangeTestController::$refreshedUid = null;
        EmailChangeTestController::$accounts = null;
        $viewRenderer = Zend_Controller_Action_HelperBroker::getStaticHelper('ViewRenderer');
        if ($viewRenderer instanceof Zend_Controller_Action_Helper_ViewRenderer) {
            $viewRenderer->view = $this->previousView;
        }
    }

    private function linkToken(): string
    {
        self::assertNotNull($this->tokens);
        // a change link always comes with the cancellation link sent to the current address (see EmailChangeService::request())
        $this->tokens->issue(self::OWNER_UID, self::CURRENT, \Episciences\User\Token\TokenPurpose::EMAIL_CHANGE_CANCEL);
        return $this->tokens->issue(self::OWNER_UID, self::NEW, \Episciences\User\Token\TokenPurpose::EMAIL_CHANGE);
    }

    private function lastView(): Zend_View
    {
        self::assertNotNull(EmailChangeTestController::$lastView);
        return EmailChangeTestController::$lastView;
    }

    private function emailOfOwner(): ?string
    {
        self::assertNotNull($this->accounts);
        return $this->accounts->emailOf(self::OWNER_UID);
    }

    /**
     * Opens the link, renders its form (which stores the form token in the session) and returns the posted fields
     * @return array<string, string>
     */
    private function openLink(string $token): array
    {
        $result = $this->dispatch(EmailChangeTestController::class, 'confirmemailchange', $this->getRequest([], ['token' => $token]));
        self::assertSame('no-store', $result->header('Cache-Control'));

        $form = $this->lastView()->form;
        self::assertInstanceOf(Zend_Form::class, $form);
        $form->render(new Zend_View());

        return [
            'token' => (string)$form->getElement('token')?->getValue(),
            'csrf_token' => (string)$form->getElement('csrf_token')?->getValue(),
        ];
    }

    public function testOpeningTheLinkShowsTheButtonWithoutChangingTheAddress(): void
    {
        $token = $this->linkToken();

        $fields = $this->openLink($token);

        self::assertTrue($this->lastView()->validLink);
        self::assertSame($token, $fields['token']);
        self::assertSame(self::NEW, $this->lastView()->pendingAddress);
        self::assertSame(self::CURRENT, $this->emailOfOwner());
    }

    public function testAnInvalidLinkIsReported(): void
    {
        $this->openLink(str_repeat('a', 64));

        self::assertFalse($this->lastView()->validLink);
    }

    public function testSubmittingTheButtonChangesTheAddress(): void
    {
        $fields = $this->openLink($this->linkToken());

        $this->dispatch(EmailChangeTestController::class, 'confirmemailchange', $this->postRequest($fields + ['confirm' => '1']));

        self::assertSame('CHANGED', $this->lastView()->status);
        self::assertSame(self::NEW, $this->emailOfOwner());
        self::assertSame([self::CURRENT], $this->sentTo, 'the former address is notified');
    }

    public function testASubmissionWithoutTheFormTokenChangesNothing(): void
    {
        $fields = $this->openLink($this->linkToken());
        $fields['csrf_token'] = 'forged';

        $this->dispatch(EmailChangeTestController::class, 'confirmemailchange', $this->postRequest($fields + ['confirm' => '1']));

        self::assertNull($this->lastView()->status);
        self::assertSame(self::CURRENT, $this->emailOfOwner());
    }

    /**
     * @return array<string, string> posted fields of the cancellation page of $token
     */
    private function openCancelLink(string $token): array
    {
        $result = $this->dispatch(EmailChangeTestController::class, 'cancelemailchange', $this->getRequest([], ['token' => $token]));
        self::assertSame('no-store', $result->header('Cache-Control'));

        $form = $this->lastView()->form;
        self::assertInstanceOf(Zend_Form::class, $form);
        $form->render(new Zend_View());

        return [
            'token' => (string)$form->getElement('token')?->getValue(),
            'csrf_token' => (string)$form->getElement('csrf_token')?->getValue(),
        ];
    }

    public function testTheCancellationLinkCancelsThePendingChangeOnSubmission(): void
    {
        self::assertNotNull($this->tokens);
        $changeToken = $this->linkToken();
        $cancelToken = $this->tokens->issue(self::OWNER_UID, self::CURRENT, \Episciences\User\Token\TokenPurpose::EMAIL_CHANGE_CANCEL);

        $fields = $this->openCancelLink($cancelToken);
        self::assertTrue($this->lastView()->validLink);
        // opening the link alone cancels nothing
        self::assertNotNull($this->tokens->find($changeToken, \Episciences\User\Token\TokenPurpose::EMAIL_CHANGE));

        $this->dispatch(EmailChangeTestController::class, 'cancelemailchange', $this->postRequest($fields + ['confirm' => '1']));

        self::assertSame('CANCELLED', $this->lastView()->status);
        self::assertNull($this->tokens->find($changeToken, \Episciences\User\Token\TokenPurpose::EMAIL_CHANGE));
        self::assertSame(self::CURRENT, $this->emailOfOwner());
    }

    public function testACancellationWithoutTheFormTokenCancelsNothing(): void
    {
        self::assertNotNull($this->tokens);
        $changeToken = $this->linkToken();
        $fields = $this->openCancelLink($this->tokens->issue(self::OWNER_UID, self::CURRENT, \Episciences\User\Token\TokenPurpose::EMAIL_CHANGE_CANCEL));
        $fields['csrf_token'] = 'forged';

        $this->dispatch(EmailChangeTestController::class, 'cancelemailchange', $this->postRequest($fields + ['confirm' => '1']));

        self::assertNull($this->lastView()->status);
        self::assertNotNull($this->tokens->find($changeToken, \Episciences\User\Token\TokenPurpose::EMAIL_CHANGE));
    }

    public function testAnInvalidCancellationLinkIsReported(): void
    {
        $this->openCancelLink(str_repeat('b', 64));

        self::assertFalse($this->lastView()->validLink);
    }

    public function testTheLoggedOwnerSessionGetsTheNewAddress(): void
    {
        // the identity is refreshed from the accounts: here the session account keeps the UID
        $this->logInAs(['member'], self::OWNER_UID);
        $fields = $this->openLink($this->linkToken());

        $this->dispatch(EmailChangeTestController::class, 'confirmemailchange', $this->postRequest($fields + ['confirm' => '1']));

        self::assertSame('CHANGED', $this->lastView()->status);
        self::assertSame(self::OWNER_UID, EmailChangeTestController::$refreshedUid);
        self::assertSame(self::NEW, \Episciences_Auth::getEmail());
    }

    public function testASessionOfAnotherAccountIsNotRefreshed(): void
    {
        $this->logInAs(['member'], 7);
        $fields = $this->openLink($this->linkToken());

        $this->dispatch(EmailChangeTestController::class, 'confirmemailchange', $this->postRequest($fields + ['confirm' => '1']));

        self::assertSame('CHANGED', $this->lastView()->status);
        self::assertNull(EmailChangeTestController::$refreshedUid);
    }

    public function testAPageLeftOpenTooLongAsksToClickAgain(): void
    {
        $fields = $this->openLink($this->linkToken());
        $fields['csrf_token'] = 'expired';

        $this->dispatch(EmailChangeTestController::class, 'confirmemailchange', $this->postRequest($fields + ['confirm' => '1']));

        self::assertTrue($this->lastView()->formExpired);
        self::assertSame(self::CURRENT, $this->emailOfOwner());
    }

    public function testGuestVisitingChangeAccountEmailRedirectsWithoutLoadingUser(): void
    {
        $router = \Zend_Controller_Front::getInstance()->getRouter();
        if ($router instanceof \Zend_Controller_Router_Rewrite) {
            $router->addDefaultRoutes();
        }
        \Episciences_Auth::getInstance()->clearIdentity();

        $result = $this->dispatch(EmailChangeTestController::class, 'changeaccountemail', $this->getRequest());

        self::assertNotNull($result->redirectUrl());
        self::assertStringContainsString('/user/login', $result->redirectUrl());
        self::assertNull($this->lastView()->form);
        self::assertSame([], $this->db->selects());
    }
}

/**
 * UserDefaultController with the e-mail change service of the test, keeping its view for the assertions
 */
final class EmailChangeTestController extends \UserDefaultController
{
    public static ?EmailChangeService $service = null;
    public static ?Zend_View $lastView = null;
    public static ?int $refreshedUid = null;
    public static ?InMemoryAccounts $accounts = null;

    public function init(): void
    {
        parent::init();
        self::$lastView = $this->view instanceof Zend_View ? $this->view : null;
    }

    protected function getEmailChangeService(): EmailChangeService
    {
        return self::$service ?? throw new \LogicException('no e-mail change service');
    }

    /**
     * The account as read again after the change: the accounts of the test hold the new address
     */
    protected function freshAccount(int $uid): Episciences_User
    {
        self::$refreshedUid = $uid;
        $fresh = self::$accounts?->load($uid);

        return $fresh ?? throw new \LogicException('no account ' . $uid);
    }
}
