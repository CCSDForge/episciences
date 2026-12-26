<?php

declare(strict_types=1);

namespace unit\modules\common\views;

use Ccsd_Form_SubForm;
use DOMDocument;
use DOMXPath;
use PHPUnit\Framework\TestCase;
use Zend_Form;
use Zend_Form_Element_Hash;
use Zend_Session;
use Zend_View;

/**
 * Rendering tests for user/edit.phtml: the profile form keeps the action set by
 * UserDefaultController::editAction(), which includes the edited account identifier,
 * loads its styles and scripts through the jQuery helper (the only one the layout outputs)
 * and sums up its errors.
 */
final class UserEditViewTest extends TestCase
{
    private function view(): Zend_View
    {
        $view = new Zend_View();
        $view->setScriptPath(APPLICATION_PATH . '/modules/common/views/scripts');
        $view->addHelperPath('ZendX/JQuery/View/Helper', 'ZendX_JQuery_View_Helper');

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

    public function testFormIsPostedToTheActionNamingTheEditedAccount(): void
    {
        $view = $this->view();

        $form = new Zend_Form();
        $form->setView($view);
        $form->setAction('/user/edit/userid/1788032');
        $form->addElement('submit', 'submit');
        $view->form = $form;

        $forms = $this->xpath($view->render('user/edit.phtml'))->query('//form');

        self::assertNotFalse($forms);
        self::assertSame(1, $forms->length);
        $formElement = $forms->item(0);
        self::assertInstanceOf(\DOMElement::class, $formElement);
        self::assertSame('/user/edit/userid/1788032', $formElement->getAttribute('action'));
    }

    public function testTheScriptsOfTheFormAreQueuedOnTheHelperOutputByTheLayout(): void
    {
        $view = $this->view();
        $view->form = new Zend_Form();

        $view->render('user/edit.phtml');

        // The account form styles are compiled into the main stylesheet (sass/pages/_users.scss)
        self::assertContains('/js/user/account-form.js', $view->jQuery()->getJavascriptFiles());
    }

    public function testTheErrorSummaryLinksTheFieldsInErrorOfEverySubFormButNotTheHiddenOnes(): void
    {
        $previousSessionTestMode = Zend_Session::$_unitTestEnabled;
        Zend_Session::$_unitTestEnabled = true;
        try {
            $view = $this->view();
            $form = new Zend_Form(['id' => 'accountedit']);
            $form->setView($view);
            $subForm = new Ccsd_Form_SubForm();
            $subForm->addElement('text', 'FIRSTNAME', ['label' => 'First name']);
            $subForm->addElement('hidden', 'UID');
            $form->addSubForm($subForm, 'ccsd');
            $form->addElement(new Zend_Form_Element_Hash('csrf_token', ['salt' => 'test']));
            $subForm->getElement('FIRSTNAME')?->addError('Value is required');
            $subForm->getElement('UID')?->addError('Not a number');
            $form->getElement('csrf_token')?->addError('The form has expired');
            $view->form = $form;

            $xpath = $this->xpath($view->render('user/edit.phtml'));
        } finally {
            Zend_Session::$_unitTestEnabled = $previousSessionTestMode;
        }

        $items = $xpath->query('//div[@id="accountedit-error-summary"]//li');
        self::assertNotFalse($items);
        self::assertSame(2, $items->length, 'the hidden UID field is not listed');

        $link = $xpath->query('//div[@id="accountedit-error-summary"]//li/a');
        self::assertNotFalse($link);
        self::assertSame(1, $link->length, 'the form token, listed first, has no field to go to');
        $anchor = $link->item(0);
        self::assertInstanceOf(\DOMElement::class, $anchor);
        self::assertSame('#FIRSTNAME', $anchor->getAttribute('href'));
        self::assertStringContainsString('First name', $anchor->textContent);
        self::assertStringContainsString('The form has expired', (string)$items->item(0)?->textContent);
    }

    public function testTheRequiredMarkerOfTheSubFormFieldsIsExplained(): void
    {
        $view = $this->view();
        $form = new \Ccsd_Form(['id' => 'accountedit']);
        $form->setView($view);
        $subForm = new Ccsd_Form_SubForm();
        $subForm->addElement('text', 'FIRSTNAME', ['label' => 'First name', 'required' => true]);
        $form->addSubForm($subForm, 'ccsd');
        $view->form = $form;

        $notices = $this->xpath($view->render('user/edit.phtml'))->query('//p[contains(., "(*)")]');

        self::assertNotFalse($notices);
        self::assertSame(1, $notices->length, 'FormRequired does not see the fields of the subforms');
    }
}
