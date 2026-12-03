<?php

declare(strict_types=1);

namespace unit\library\Ccsd\User\Form;

use Ccsd_User_Form_AccountEditEmail;
use Ccsd_User_Form_Accountchangepassword;
use Ccsd_User_Form_Accountlostlogin;
use Ccsd_User_Form_Accountlostpassword;
use Ccsd_User_Form_Accountresetpassword;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Episciences\User\Validate\EmailAvailability;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Zend_Form;
use Zend_Form_Element_Hash;
use Zend_Session;
use Zend_View;

/**
 * The account forms other than creation and edition (password, e-mail address, lost login and password) tie their
 * fields to their help and errors like the creation and edition forms (see AccountFieldsAccessibility)
 */
final class AccountFormsAccessibilityTest extends TestCase
{
    private bool $previousSessionTestMode = false;

    protected function setUp(): void
    {
        $this->previousSessionTestMode = Zend_Session::$_unitTestEnabled;
        Zend_Session::$_unitTestEnabled = true;
    }

    protected function tearDown(): void
    {
        Zend_Session::$_unitTestEnabled = $this->previousSessionTestMode;
    }

    /**
     * @return iterable<string, array{callable(): Zend_Form, string}>
     */
    public static function formProvider(): iterable
    {
        yield 'lost login' => [static fn(): Zend_Form => new Ccsd_User_Form_Accountlostlogin(), 'EMAIL'];
        yield 'lost password' => [static fn(): Zend_Form => new Ccsd_User_Form_Accountlostpassword(), 'USERNAME'];
        yield 'password change' => [static fn(): Zend_Form => new Ccsd_User_Form_Accountchangepassword(), 'PREVIOUS_PASSWORD'];
        yield 'password reset' => [
            static fn(): Zend_Form => (new Ccsd_User_Form_Accountresetpassword())->setAccount('jdoe', 'jdoe@example.org'),
            'PASSWORD',
        ];
        yield 'e-mail address change' => [
            static function (): Zend_Form {
                $form = new Ccsd_User_Form_AccountEditEmail(['excludeUid' => 1, 'currentEmail' => 'old@example.org']);
                // no database lookup: an empty address stops at NotEmpty anyway
                $form->getElement('EMAIL')?->removeValidator(EmailAvailability::class);

                return $form;
            },
            'EMAIL',
        ];
    }

    private function input(Zend_Form $form, string $name): DOMElement
    {
        $form->setView(new Zend_View());
        // the form token is not rendered without a session
        foreach ($form->getElements() as $element) {
            if ($element instanceof Zend_Form_Element_Hash) {
                $form->removeElement($element->getName());
            }
        }
        $document = new DOMDocument();
        libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="utf-8"?>' . $form->render());
        libxml_clear_errors();

        $input = (new DOMXPath($document))->query(sprintf('//input[@name="%s"]', $name))->item(0);
        self::assertInstanceOf(DOMElement::class, $input);

        return $input;
    }

    /**
     * @param callable(): Zend_Form $factory
     */
    #[DataProvider('formProvider')]
    public function testARequiredFieldIsMarkedAndRefersToItsHelp(callable $factory, string $name): void
    {
        $input = $this->input($factory(), $name);

        self::assertSame('required', $input->getAttribute('required'));
        self::assertSame($name . '-help', $input->getAttribute('aria-describedby'));
        self::assertFalse($input->hasAttribute('aria-invalid'));
    }

    /**
     * @param callable(): Zend_Form $factory
     */
    #[DataProvider('formProvider')]
    public function testAnEmptyFieldIsFlaggedAndRefersToItsHelpAndErrors(callable $factory, string $name): void
    {
        $form = $factory();
        self::assertFalse($form->isValid([]));

        $field = $form->getElement($name);
        self::assertNotNull($field);
        self::assertSame('true', $field->getAttrib('aria-invalid'));
        self::assertSame($name . '-help ' . $name . '-errors', $field->getAttrib('aria-describedby'));
        $htmlTag = $field->getDecorator('HtmlTag');
        $errors = $field->getDecorator('Errors');
        self::assertInstanceOf(\Zend_Form_Decorator_Abstract::class, $htmlTag);
        self::assertInstanceOf(\Zend_Form_Decorator_Abstract::class, $errors);
        self::assertStringContainsString('has-error', (string)$htmlTag->getOption('class'));
        self::assertSame($name . '-errors', $errors->getOption('id'));
    }
}
