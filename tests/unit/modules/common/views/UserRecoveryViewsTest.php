<?php

declare(strict_types=1);

namespace unit\modules\common\views;

use Ccsd_User_Form_Accountlostlogin;
use Ccsd_User_Form_Accountlostpassword;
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
 * Rendering and a11y tests for user/lostlogin.phtml and user/lostpassword.phtml.
 */
final class UserRecoveryViewsTest extends TestCase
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
    private function render(string $script, array $vars): DOMXPath
    {
        $view = new Zend_View();
        $view->setScriptPath(APPLICATION_PATH . '/modules/common/views/scripts');
        $view->addHelperPath('ZendX/JQuery/View/Helper', 'ZendX_JQuery_View_Helper');
        $view->addHelperPath('Episciences/View/Helper', 'Episciences_View_Helper');
        $view->assign($vars);

        $document = new DOMDocument();
        libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="utf-8"?>' . $view->render($script));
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

    public function testLostLoginFormShowsAccessibleProcessExplanationAndEmailAutocomplete(): void
    {
        $form = new Ccsd_User_Form_Accountlostlogin();
        $xpath = $this->render('user/lostlogin.phtml', ['form' => $form]);

        $section = $this->single($xpath, '//section[contains(@class, "account-recovery-intro")]');
        $headingId = $section->getAttribute('aria-labelledby');
        self::assertNotSame('', $headingId);
        $this->single($xpath, '//h2[@id="' . $headingId . '"]');

        $steps = $xpath->query('//section[contains(@class, "account-recovery-intro")]//ol/li');
        self::assertNotFalse($steps);
        self::assertSame(3, $steps->length);

        $emailInput = $this->single($xpath, '//input[@name="EMAIL"]');
        self::assertSame('email', $emailInput->getAttribute('autocomplete'));
        self::assertSame('email', $emailInput->getAttribute('inputmode'));

        $this->single($xpath, '//nav[contains(@class, "account-recovery-links")]//a[@href="/user/lostpassword"]');
        $this->single($xpath, '//nav[contains(@class, "account-recovery-links")]//a[@href="/user/login"]');
    }

    public function testLostLoginConfirmationIsAnnouncedWithRoleStatus(): void
    {
        $xpath = $this->render('user/lostlogin.phtml', [
            'resultMessage' => Ccsd_User_Models_User::ACCOUNT_LOST_LOGIN_FOUND,
        ]);

        $this->single($xpath, '//div[contains(@class, "alert-info") and @role="status"]');
        $this->single($xpath, '//a[@href="/user/login" and contains(@class, "btn-primary")]');
        $this->single($xpath, '//a[@href="/user/lostpassword"]');
    }

    public function testLostPasswordFormShowsAccessibleProcessExplanationAndUsernameAutocomplete(): void
    {
        $form = new Ccsd_User_Form_Accountlostpassword();
        $xpath = $this->render('user/lostpassword.phtml', ['form' => $form]);

        $section = $this->single($xpath, '//section[contains(@class, "account-recovery-intro")]');
        $headingId = $section->getAttribute('aria-labelledby');
        self::assertNotSame('', $headingId);
        $this->single($xpath, '//h2[@id="' . $headingId . '"]');

        $steps = $xpath->query('//section[contains(@class, "account-recovery-intro")]//ol/li');
        self::assertNotFalse($steps);
        self::assertSame(3, $steps->length);

        $usernameInput = $this->single($xpath, '//input[@name="USERNAME"]');
        self::assertSame('username', $usernameInput->getAttribute('autocomplete'));

        $this->single($xpath, '//nav[contains(@class, "account-recovery-links")]//a[@href="/user/lostlogin"]');
        $this->single($xpath, '//nav[contains(@class, "account-recovery-links")]//a[@href="/user/login"]');
    }

    public function testLostPasswordConfirmationIsAnnouncedAndLinksBackToLogin(): void
    {
        $xpath = $this->render('user/lostpassword.phtml', [
            'resultMessage' => Ccsd_User_Models_User::ACCOUNT_VALID_USERNAME,
        ]);

        $this->single($xpath, '//div[contains(@class, "alert-info") and @role="status"]');
        $this->single($xpath, '//a[@href="/user/login" and contains(@class, "btn-primary")]');
    }
}
