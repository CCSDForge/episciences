<?php

declare(strict_types=1);

namespace unit\modules\common\controllers;

use Episciences_User;
use Episciences_User_Form_Edit;
use unit\modules\ControllerTestCase;
use Zend_Controller_Action_Helper_ViewRenderer;
use Zend_Controller_Action_HelperBroker;
use Zend_Controller_Front;
use Zend_Controller_Router_Rewrite;
use Zend_Form_Element_Hash;
use Zend_View;
use Zend_View_Interface;

require_once APPLICATION_PATH . '/modules/common/controllers/UserDefaultController.php';

/**
 * The email is display-only in the profile form (UserDefaultController::editAction()):
 * a flat browser submission without EMAIL is accepted, a forged EMAIL (flat or nested)
 * is never saved, and the stored address is still shown after a validation error.
 */
final class UserDefaultControllerEditEmailTest extends ControllerTestCase
{
    private const OWNER_UID = 1788032;
    private const STORED_EMAIL = 'stored@example.org';

    private ?Zend_View_Interface $previousView = null;

    protected function setUp(): void
    {
        $this->logInAs(['member'], self::OWNER_UID);

        ProfileEditTestController::$savedUser = null;
        ProfileEditTestController::$lastView = null;
        ProfileEditTestController::$storedEmail = self::STORED_EMAIL;

        $router = Zend_Controller_Front::getInstance()->getRouter();
        if ($router instanceof Zend_Controller_Router_Rewrite) {
            $router->addDefaultRoutes();
        }

        $viewRenderer = Zend_Controller_Action_HelperBroker::getStaticHelper('ViewRenderer');
        self::assertInstanceOf(Zend_Controller_Action_Helper_ViewRenderer::class, $viewRenderer);
        $this->previousView = $viewRenderer->view;
        $viewRenderer->setView(new Zend_View());
    }

    protected function tearDown(): void
    {
        ProfileEditTestController::$savedUser = null;
        ProfileEditTestController::$lastView = null;
        $viewRenderer = Zend_Controller_Action_HelperBroker::getStaticHelper('ViewRenderer');
        if ($viewRenderer instanceof Zend_Controller_Action_Helper_ViewRenderer) {
            $viewRenderer->view = $this->previousView;
        }
    }

    private function csrfTokenFromGet(): string
    {
        $this->dispatch(ProfileEditTestController::class, 'edit', $this->getRequest());
        $form = $this->lastForm();
        $csrfElement = $form->getSubForm('ccsd')?->getElement('csrf_token');
        self::assertInstanceOf(Zend_Form_Element_Hash::class, $csrfElement);
        $csrfElement->initCsrfToken();

        return (string)$csrfElement->getHash();
    }

    private function lastForm(): Episciences_User_Form_Edit
    {
        self::assertNotNull(ProfileEditTestController::$lastView);
        $form = ProfileEditTestController::$lastView->form;
        self::assertInstanceOf(Episciences_User_Form_Edit::class, $form);

        return $form;
    }

    public function testFlatProfileSubmissionWithoutEmailSavesSubmittedFieldsWithStoredEmail(): void
    {
        $csrf = $this->csrfTokenFromGet();

        $result = $this->dispatch(ProfileEditTestController::class, 'edit', $this->postRequest([
            'submit' => '',
            'UID' => (string)self::OWNER_UID,
            'FIRSTNAME' => 'Jane',
            'LASTNAME' => 'Doe',
            'LANGUEID' => 'en',
            'csrf_token' => $csrf,
        ]));

        self::assertNotNull($result->redirectUrl());
        self::assertNotNull(ProfileEditTestController::$savedUser);
        self::assertSame(self::STORED_EMAIL, ProfileEditTestController::$savedUser->getEmail());
        self::assertSame('Jane', ProfileEditTestController::$savedUser->getFirstname());
        self::assertSame('Doe', ProfileEditTestController::$savedUser->getLastname());
        self::assertSame(self::OWNER_UID, (int)ProfileEditTestController::$savedUser->getUid());
    }

    public function testForgedFlatEmailIsIgnoredAndStoredEmailIsSaved(): void
    {
        $csrf = $this->csrfTokenFromGet();

        $result = $this->dispatch(ProfileEditTestController::class, 'edit', $this->postRequest([
            'submit' => '',
            'UID' => (string)self::OWNER_UID,
            'FIRSTNAME' => 'Jane',
            'LASTNAME' => 'Doe',
            'EMAIL' => 'forged@example.org',
            'LANGUEID' => 'en',
            'csrf_token' => $csrf,
        ]));

        self::assertNotNull($result->redirectUrl());
        self::assertNotNull(ProfileEditTestController::$savedUser);
        self::assertSame(self::STORED_EMAIL, ProfileEditTestController::$savedUser->getEmail());
    }

    public function testForgedNestedEmailIsIgnoredAndStoredEmailIsSaved(): void
    {
        $csrf = $this->csrfTokenFromGet();

        $result = $this->dispatch(ProfileEditTestController::class, 'edit', $this->postRequest([
            'submit' => '',
            'ccsd' => [
                'UID' => (string)self::OWNER_UID,
                'FIRSTNAME' => 'Jane',
                'LASTNAME' => 'Doe',
                'EMAIL' => 'forged@example.org',
                'csrf_token' => $csrf,
            ],
            'episciences' => [
                'LANGUEID' => 'en',
            ],
        ]));

        self::assertNotNull($result->redirectUrl());
        self::assertNotNull(ProfileEditTestController::$savedUser);
        self::assertSame(self::STORED_EMAIL, ProfileEditTestController::$savedUser->getEmail());
    }

    public function testStoredEmailAndSubmittedFieldsRemainDisplayedAfterValidationError(): void
    {
        $csrf = $this->csrfTokenFromGet();

        $result = $this->dispatch(ProfileEditTestController::class, 'edit', $this->postRequest([
            'submit' => '',
            'UID' => (string)self::OWNER_UID,
            'FIRSTNAME' => 'Jane',
            'LASTNAME' => '',
            'EMAIL' => 'forged@example.org',
            'LANGUEID' => 'en',
            'csrf_token' => $csrf,
        ]));

        self::assertNull($result->redirectUrl());
        self::assertNull(ProfileEditTestController::$savedUser);

        $ccsdSubForm = $this->lastForm()->getSubForm('ccsd');
        self::assertNotNull($ccsdSubForm);
        self::assertSame(self::STORED_EMAIL, $ccsdSubForm->getElement('EMAIL')?->getValue());
        self::assertSame('Jane', $ccsdSubForm->getElement('FIRSTNAME')?->getValue());
        self::assertSame((string)self::OWNER_UID, $ccsdSubForm->getElement('UID')?->getValue());
    }
}

/**
 * UserDefaultController exercising editAction() without database access.
 */
final class ProfileEditTestController extends \UserDefaultController
{
    public static ?Episciences_User $savedUser = null;
    public static ?Zend_View $lastView = null;
    public static string $storedEmail = 'stored@example.org';

    public function init(): void
    {
        parent::init();
        self::$lastView = $this->view instanceof Zend_View ? $this->view : null;
    }

    /**
     * @return array{cas: array<string, mixed>, local: array<string, mixed>, email: ?string}
     */
    protected function loadProfileAccountForEdit(int $userId, Episciences_User $user): array
    {
        $cas = [
            'UID' => $userId,
            'USERNAME' => 'jdoe',
            'FIRSTNAME' => 'Jane',
            'LASTNAME' => 'Doe',
            'EMAIL' => self::$storedEmail,
            'LANGUEID' => 'en',
        ];
        $user->setOptions($cas);

        return [
            'cas' => $cas,
            'local' => ['UID' => $userId, 'SCREEN_NAME' => 'Jane Doe', 'LANGUEID' => 'en'],
            'email' => self::$storedEmail,
        ];
    }

    protected function createProfileEditForm(int $userId): Episciences_User_Form_Edit
    {
        $form = parent::createProfileEditForm($userId);
        // File upload elements require $_FILES entries that do not exist in CLI unit tests
        $form->getSubForm('ccsd')?->removeElement('PHOTO');

        return $form;
    }

    protected function saveEditedProfile(Episciences_User $user): bool
    {
        self::$savedUser = $user;

        return true;
    }

    protected function refreshOwnProfileSession(Episciences_User $user): void
    {
        // No database reload in controller unit test
    }
}
