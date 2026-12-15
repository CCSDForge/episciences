<?php

declare(strict_types=1);

namespace unit\modules\common\views;

use Ccsd_User_Form_AccountEditEmail;
use Ccsd_User_Form_Accountchangepassword;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Episciences\User\Form\AccountFormAssets;
use Episciences\User\Validate\EmailAvailability;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Zend_Controller_Front;
use Zend_Controller_Request_Http;
use Zend_Form_Element_Hash;
use Zend_View;

/**
 * The password change and e-mail address change pages render their form like the account creation and edition
 * pages (user/account_form.phtml): required fields notice, error summary, shared scripts
 */
final class UserAccountFormViewsTest extends TestCase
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

    private function view(): Zend_View
    {
        $view = new Zend_View();
        $view->setScriptPath(APPLICATION_PATH . '/modules/common/views/scripts');
        $view->addHelperPath('ZendX/JQuery/View/Helper', 'ZendX_JQuery_View_Helper');
        $view->addHelperPath('Episciences/View/Helper', 'Episciences_View_Helper');

        return $view;
    }

    private function xpath(string $html): DOMXPath
    {
        $document = new DOMDocument();
        libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="utf-8"?>' . $html);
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

    private function passwordForm(): Ccsd_User_Form_Accountchangepassword
    {
        $form = new Ccsd_User_Form_Accountchangepassword();
        // the form token is not rendered without a session
        foreach ($form->getElements() as $element) {
            if ($element instanceof Zend_Form_Element_Hash) {
                $form->removeElement($element->getName());
            }
        }

        return $form;
    }

    public function testThePasswordChangePageSumsUpItsErrorsAndQueuesTheScriptsOfItsFields(): void
    {
        $view = $this->view();
        $form = $this->passwordForm();
        $form->setView($view);
        $form->getElement('PREVIOUS_PASSWORD')?->addError('Wrong password');
        $view->form = $form;

        $xpath = $this->xpath($view->render('user/changepassword.phtml'));

        $this->single($xpath, '//section[@class="account-intro"][@role="note"]');
        $this->single($xpath, '//form[@id="changepassword"][@data-account-form="1"]');
        $summary = $this->single($xpath, '//div[@id="changepassword-error-summary"][@data-error-summary]');
        self::assertSame('#PREVIOUS_PASSWORD', $this->single($xpath, '//div[@data-error-summary]//a')->getAttribute('href'));
        self::assertStringContainsString('Wrong password', $summary->textContent);
        // the required marker is explained once, by the form itself (Ccsd_Form_Decorator_FormRequired)
        $this->single($xpath, '//*[contains(@class, "ccsd_form_required")]');
        $notices = $xpath->query('//p[contains(., "(*)")]');
        self::assertNotFalse($notices);
        self::assertSame(0, $notices->length);

        $scripts = $view->jQuery()->getJavascriptFiles();
        self::assertContains(AccountFormAssets::FORM_SCRIPT, $scripts);
        self::assertContains(AccountFormAssets::PASSWORD_VISIBILITY_SCRIPT, $scripts);
    }

    public function testAFormWithoutErrorsHasNoSummary(): void
    {
        $view = $this->view();
        $form = $this->passwordForm();
        $form->setView($view);
        $view->form = $form;

        $xpath = $this->xpath($view->render('user/changepassword.phtml'));

        $summaries = $xpath->query('//*[@data-error-summary]');
        self::assertNotFalse($summaries);
        self::assertSame(0, $summaries->length);
    }

    public function testTheEmailChangePageCancelLinkFollowsTheRoutes(): void
    {
        $view = $this->view();
        $form = new Ccsd_User_Form_AccountEditEmail(['excludeUid' => 7, 'currentEmail' => 'old@example.org']);
        $form->getElement('EMAIL')?->removeValidator(EmailAvailability::class);
        foreach ($form->getElements() as $element) {
            if ($element instanceof Zend_Form_Element_Hash) {
                $form->removeElement($element->getName());
            }
        }
        $form->setView($view);
        $view->assign([
            'form' => $form,
            'confirmationRequired' => false,
            'isNotAllowedToChangeEmail' => false,
            'currentEmail' => 'old@example.org',
            'cancelParams' => ['userid' => 7],
        ]);

        $xpath = $this->xpath($view->render('user/change-account-email.phtml'));

        self::assertSame('/user/edit/userid/7', $this->single($xpath, '//p[@class="text-center"]/a')->getAttribute('href'));
        $this->single($xpath, '//form[@id="accounteditemail"][@data-account-form="1"]');
        $input = $this->single($xpath, '//input[@name="EMAIL"]');
        self::assertSame('required', $input->getAttribute('required'));
        self::assertStringNotContainsString('input-sm', $input->getAttribute('class'));
    }
}
