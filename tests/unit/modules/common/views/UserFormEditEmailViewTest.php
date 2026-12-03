<?php

declare(strict_types=1);

namespace unit\modules\common\views;

use Ccsd_Form_Decorator_Picture;
use Ccsd_Form_SubForm;
use Ccsd_User_Form_Accountedit;
use DOMDocument;
use DOMElement;
use DOMXPath;
use PHPUnit\Framework\TestCase;
use Zend_View;

/**
 * Rendering tests for user/form_edit.phtml: the email is changed on a dedicated page,
 * so the profile form shows it as text next to an "Edit" link, not as a locked field.
 */
final class UserFormEditEmailViewTest extends TestCase
{
    private function render(string $email): DOMXPath
    {
        // The url() view helper needs a router holding the default route
        $router = \Zend_Controller_Front::getInstance()->getRouter();
        if (!$router->hasRoute('default')) {
            $router->addDefaultRoutes();
        }

        $view = new Zend_View();
        $view->setScriptPath(APPLICATION_PATH . '/modules/common/views/scripts');
        $view->addHelperPath('ZendX/JQuery/View/Helper', 'ZendX_JQuery_View_Helper');
        $view->addHelperPath(dirname(APPLICATION_PATH) . '/library/Episciences/View/Helper', 'Episciences_View_Helper_');

        $accountForm = new Ccsd_User_Form_Accountedit();
        $subForm = new Ccsd_Form_SubForm();
        $subForm->setElements($accountForm->getElements());
        $subForm->setView($view);
        $subForm->setDecorators([['ViewScript', ['viewScript' => 'user/form_edit.phtml', 'name' => 'ccsd']]]);
        // Like Episciences_User_Form_Edit: the photo decorator needs the account identifier
        $picture = $subForm->getElement('PHOTO')?->getDecorator('Picture');
        self::assertInstanceOf(Ccsd_Form_Decorator_Picture::class, $picture);
        $picture->setUID(1788032);
        $subForm->getElement('UID')?->setValue('1788032');
        $subForm->getElement('EMAIL')?->setValue($email);

        $document = new DOMDocument();
        libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="utf-8"?>' . $subForm->render());
        libxml_clear_errors();

        return new DOMXPath($document);
    }

    private function countNodes(DOMXPath $xpath, string $query): int
    {
        $nodes = $xpath->query($query);
        self::assertNotFalse($nodes);
        return $nodes->length;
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

    public function testTheEmailIsShownAsTextWithoutAnInput(): void
    {
        $xpath = $this->render('someone@example.org');

        self::assertSame(0, $this->countNodes($xpath, '//input[@name="EMAIL"]'));
        $email = $this->single($xpath, '//p[@class="form-control-static"]/span[@class="user-email"]');
        self::assertSame('someone@example.org', $email->textContent);
    }

    public function testTheEditLinkLeadsToTheChangePageOfTheEditedAccount(): void
    {
        $xpath = $this->render('someone@example.org');

        $link = $this->single($xpath, '//p[@class="form-control-static"]/a');
        self::assertSame('/user/change_account_email?userid=1788032', $link->getAttribute('href'));
        // WCAG 2.5.3: the accessible name contains the visible text
        self::assertStringStartsWith(trim($link->textContent), $link->getAttribute('aria-label'));
    }

    public function testTheEmailIsEscaped(): void
    {
        $xpath = $this->render('<b>x</b>@example.org');

        self::assertSame(0, $this->countNodes($xpath, '//b'));
        $email = $this->single($xpath, '//span[@class="user-email"]');
        self::assertSame('<b>x</b>@example.org', $email->textContent);
    }
}
