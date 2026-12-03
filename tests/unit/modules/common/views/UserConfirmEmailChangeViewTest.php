<?php

declare(strict_types=1);

namespace unit\modules\common\views;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Zend_Controller_Front;
use Zend_Controller_Request_Http;
use Zend_Form;
use Zend_View;

/**
 * Rendering tests for user/confirmemailchange.phtml: a button while the link is valid, then the outcome.
 */
final class UserConfirmEmailChangeViewTest extends TestCase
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

        return $view->render('user/confirmemailchange.phtml');
    }

    public function testAValidLinkShowsTheConfirmationForm(): void
    {
        $form = new Zend_Form();
        $form->addElement('submit', 'confirm', ['label' => 'Confirmer la nouvelle adresse']);

        $html = $this->render(['validLink' => true, 'pendingAddress' => '<b>new</b>@example.org', 'form' => $form]);

        self::assertStringContainsString('<form', $html);
        // the new address is shown, escaped
        self::assertStringContainsString('<strong>&lt;b&gt;new&lt;/b&gt;@example.org</strong>', $html);
        self::assertStringContainsString('action="/user/confirmemailchange"', $html);
        self::assertStringNotContainsString('alert', $html);
    }

    /**
     * @return array<string, array{array<string, mixed>, string, bool}>
     */
    public static function outcomeProvider(): array
    {
        return [
            'invalid link' => [['validLink' => false], 'alert-danger', true],
            'changed' => [['status' => 'CHANGED'], 'alert-success', false],
            'address taken' => [['status' => 'ADDRESS_TAKEN'], 'alert-danger', true],
            'failure' => [['status' => 'FAILED'], 'alert-danger', true],
            'unknown status' => [['status' => 'SOMETHING'], 'alert-danger', true],
        ];
    }

    /**
     * @param array<string, mixed> $vars
     */
    #[DataProvider('outcomeProvider')]
    public function testTheOutcomeIsShownWithoutTheForm(array $vars, string $alertClass, bool $linksToTheChangePage): void
    {
        $html = $this->render($vars);

        self::assertStringContainsString($alertClass, $html);
        self::assertStringNotContainsString('<form', $html);
        self::assertSame($linksToTheChangePage, str_contains($html, 'href="/user/change_account_email"'));
        self::assertSame(!$linksToTheChangePage, str_contains($html, 'href="/user/dashboard"'));
    }
}
