<?php

declare(strict_types=1);

namespace unit\modules\common\controllers;

use Episciences_Acl;
use Episciences_User;
use unit\modules\ControllerTestCase;
use UserDefaultController;
use Zend_Auth;
use Zend_Controller_Front;
use Zend_Controller_Request_HttpTestCase;
use Zend_Controller_Router_Rewrite;
use Zend_Form;
use Zend_Form_Element_Hash;

/**
 * The fields of the API password form refer to their help text and to their error messages (WCAG 1.3.1, 3.3.1).
 */
final class UserDefaultControllerApiPasswordFormTest extends ControllerTestCase
{
    #[\Override]
    protected function setUp(): void
    {
        self::loadController('common', 'UserDefaultController');
        $router = Zend_Controller_Front::getInstance()->getRouter();
        if ($router instanceof Zend_Controller_Router_Rewrite) {
            $router->addDefaultRoutes();
        }
        $this->logInAs([Episciences_Acl::ROLE_MEMBER]);
    }

    public function testTheRefusedFieldsReferToTheirErrors(): void
    {
        $form = $this->form($this->postRequest(['submit' => '1', 'API_PASSWORD' => 'short', 'API_PASSWORD_VERIFY' => 'other']));

        foreach (['API_PASSWORD', 'API_PASSWORD_VERIFY'] as $name) {
            $html = (string)$form->getElement($name)?->render();

            self::assertMatchesRegularExpression('#<input[^>]*aria-invalid="true"#', $html);
            self::assertMatchesRegularExpression('#<input[^>]*aria-describedby="' . $name . '-help ' . $name . '-errors"#', $html);
            self::assertStringContainsString('id="' . $name . '-help"', $html);
            self::assertStringContainsString('id="' . $name . '-errors"', $html);
        }
    }

    public function testTheFieldsReferToTheirHelpTextBeforeTheFormIsSent(): void
    {
        $html = (string)$this->form($this->getRequest())->getElement('API_PASSWORD')?->render();

        self::assertMatchesRegularExpression('#<input[^>]*aria-describedby="API_PASSWORD-help"#', $html);
        self::assertStringNotContainsString('aria-invalid', $html);
    }

    public function testTheFormIsShownAgainWithAMessageWhenThePasswordIsNotSaved(): void
    {
        $token = $this->form($this->getRequest())->getElement('csrf_token');
        self::assertInstanceOf(Zend_Form_Element_Hash::class, $token);
        $token->initCsrfToken();

        $user = $this->getMockBuilder(Episciences_User::class)
            ->setConstructorArgs([['UID' => self::UID]])
            ->onlyMethods(['save'])
            ->getMock();
        $user->expects(self::once())->method('save')->willReturn(false);
        Zend_Auth::getInstance()->getStorage()->write($user);

        $result = $this->dispatch(UserDefaultController::class, 'resetapipassword', $this->postRequest([
            'submit' => '1',
            'API_PASSWORD' => 'long-enough',
            'API_PASSWORD_VERIFY' => 'long-enough',
            'csrf_token' => $token->getHash(),
        ]));

        self::assertFalse($result->stopped);
        self::assertStringContainsString('alert-danger', (string)$result->view?->resultMessage);
        self::assertInstanceOf(Zend_Form::class, $result->view?->form);
    }

    private function form(Zend_Controller_Request_HttpTestCase $request): Zend_Form
    {
        $form = $this->dispatch(UserDefaultController::class, 'resetapipassword', $request)->view->form;
        self::assertInstanceOf(Zend_Form::class, $form);

        return $form;
    }
}
