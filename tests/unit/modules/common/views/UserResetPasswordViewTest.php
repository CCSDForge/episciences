<?php

declare(strict_types=1);

namespace unit\modules\common\views;

use Ccsd_User_Form_Accountresetpassword;
use Ccsd_User_Models_User;
use DOMDocument;
use DOMElement;
use DOMXPath;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Zend_Controller_Front;
use Zend_Controller_Request_Http;
use Zend_View;

/**
 * Rendering tests for user/resetpassword.phtml: the page names the account, its messages are announced, and each
 * outcome leads to the next step
 */
final class UserResetPasswordViewTest extends TestCase
{
    private bool $requestWasSet = false;

    protected function setUp(): void
    {
        // The url() view helper needs a router holding the default route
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
    private function render(array $vars): DOMXPath
    {
        $view = new Zend_View();
        $view->setScriptPath(APPLICATION_PATH . '/modules/common/views/scripts');
        $view->addHelperPath('ZendX/JQuery/View/Helper', 'ZendX_JQuery_View_Helper');
        $view->addHelperPath('Episciences/View/Helper', 'Episciences_View_Helper');
        $view->assign($vars);

        $document = new DOMDocument();
        libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="utf-8"?>' . $view->render('user/resetpassword.phtml'));
        libxml_clear_errors();

        return new DOMXPath($document);
    }

    private function single(DOMXPath $xpath, string $query): DOMElement
    {
        $nodes = $xpath->query($query);
        self::assertNotFalse($nodes);
        self::assertSame(1, $nodes->length, $query);
        $node = $nodes->item(0);
        self::assertInstanceOf(DOMElement::class, $node);

        return $node;
    }

    public function testTheFormNamesTheAccountWithItsLoginEscaped(): void
    {
        $form = (new Ccsd_User_Form_Accountresetpassword())->setAccount('<b>jdoe</b>', 'jdoe@example.org');
        $xpath = $this->render(['form' => $form, 'username' => '<b>jdoe</b>', 'activatesAccount' => false]);

        self::assertSame('<b>jdoe</b>', $this->single($xpath, '//strong[@class="user-login"]')->textContent);
        self::assertSame('/user/resetpassword', $this->single($xpath, '//form')->getAttribute('action'));
        $this->single($xpath, '//input[@name="PASSWORD"]');
    }

    public function testAnUnusableLinkIsAnnouncedAndLeadsToANewLink(): void
    {
        $xpath = $this->render(['resultMessage' => Ccsd_User_Models_User::ACCOUNT_RESET_PASSWORD_FAILURE]);

        $this->single($xpath, '//div[contains(@class, "alert-danger")][@role="alert"]');
        self::assertSame('/user/lostpassword', $this->single($xpath, '//a[contains(@class, "btn-primary")]')->getAttribute('href'));
        $forms = $xpath->query('//form');
        self::assertNotFalse($forms);
        self::assertSame(0, $forms->length);
    }

    public function testAChangedPasswordIsAnnouncedAndLeadsToTheLoginPage(): void
    {
        $xpath = $this->render(['resultMessage' => Ccsd_User_Models_User::ACCOUNT_RESET_PASSWORD_SUCCESS, 'activatesAccount' => false]);

        $this->single($xpath, '//div[contains(@class, "alert-success")][@role="status"]');
        self::assertSame('/user/login', $this->single($xpath, '//a[contains(@class, "btn-primary")]')->getAttribute('href'));
    }
}
