<?php

declare(strict_types=1);

namespace unit\modules\common\views;

use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Zend_Controller_Front;
use Zend_Controller_Request_Http;
use Zend_Form;
use Zend_View;

/**
 * Rendering tests for user/cancelemailchange.phtml: a button while the link is valid, then the outcome.
 */
final class UserCancelEmailChangeViewTest extends TestCase
{
    private bool $requestWasSet = false;

    protected function setUp(): void
    {
        $front = Zend_Controller_Front::getInstance();
        if ($front->getRequest() === null) {
            $front->setRequest(new Zend_Controller_Request_Http('http://localhost/'));
            $this->requestWasSet = true;
        }
        $router = $front->getRouter();
        if (!$router->hasRoute('default')) {
            $router->addDefaultRoutes();
        }
    }

    protected function tearDown(): void
    {
        if ($this->requestWasSet) {
            (new ReflectionProperty(Zend_Controller_Front::class, '_request'))->setValue(Zend_Controller_Front::getInstance(), null);
        }
    }

    /**
     * @param array<string, mixed> $vars
     */
    private function render(array $vars): string
    {
        $view = new Zend_View();
        $view->setScriptPath(APPLICATION_PATH . '/modules/common/views/scripts');
        $view->addHelperPath(dirname(APPLICATION_PATH) . '/library/Episciences/View/Helper', 'Episciences_View_Helper_');
        foreach ($vars as $name => $value) {
            $view->$name = $value;
        }

        return $view->render('user/cancelemailchange.phtml');
    }

    public function testAValidLinkShowsTheCancellationForm(): void
    {
        $form = new Zend_Form();
        $form->addElement('submit', 'confirm', ['label' => 'Annuler le changement']);

        $html = $this->render(['validLink' => true, 'form' => $form]);

        self::assertStringContainsString('action="/user/cancelemailchange"', $html);
        self::assertStringNotContainsString('alert', $html);
    }

    public function testACancelledChangeSuggestsResettingThePasswordForAGuest(): void
    {
        $html = $this->render(['status' => 'CANCELLED', 'isLogged' => false]);

        self::assertStringContainsString('alert-success', $html);
        self::assertStringContainsString('role="status"', $html);
        self::assertStringContainsString('href="/user/lostpassword"', $html);
        self::assertStringNotContainsString('href="/user/changepassword"', $html);
        self::assertStringNotContainsString('<form', $html);
    }

    public function testACancelledChangeSuggestsChangingThePasswordForALoggedInUser(): void
    {
        $html = $this->render(['status' => 'CANCELLED', 'isLogged' => true]);

        self::assertStringContainsString('alert-success', $html);
        self::assertStringContainsString('role="status"', $html);
        self::assertStringContainsString('href="/user/changepassword"', $html);
        self::assertStringNotContainsString('href="/user/lostpassword"', $html);
        self::assertStringNotContainsString('<form', $html);
    }

    public function testAnInvalidLinkIsReported(): void
    {
        foreach ([['validLink' => false], ['status' => 'INVALID_LINK'], ['status' => 'SOMETHING']] as $vars) {
            $html = $this->render($vars);

            self::assertStringContainsString('alert-danger', $html);
            self::assertStringContainsString('role="alert"', $html);
            self::assertStringNotContainsString('<form', $html);
        }
    }

    public function testAFailedCancellationIsReported(): void
    {
        $html = $this->render(['status' => 'FAILED']);

        self::assertStringContainsString('alert-danger', $html);
        self::assertStringContainsString('pas pu être annulée', $html);
        self::assertStringNotContainsString('<form', $html);
    }

    public function testAnExpiredFormAsksToClickAgain(): void
    {
        $form = new Zend_Form();
        $form->addElement('submit', 'confirm', ['label' => 'Annuler le changement']);

        $html = $this->render(['validLink' => true, 'formExpired' => true, 'form' => $form]);

        self::assertStringContainsString('alert-warning', $html);
        self::assertStringContainsString('<form', $html);
    }
}
