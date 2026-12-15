<?php

declare(strict_types=1);

namespace unit\library\Ccsd\User\Form;

use Ccsd_User_Form_Accountchangepassword;
use Ccsd_User_Form_Accountcreate;
use Ccsd_User_Form_Accountresetpassword;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Episciences\User\PasswordPolicy;
use Episciences_User_Form_Create;
use PHPUnit\Framework\TestCase;
use Zend_Form;
use Zend_View;

/**
 * New password fields of the account forms (creation, change from the profile, reset link): the password policy,
 * the autofill hints, and the help and error messages tied to each field
 */
final class NewPasswordFormsTest extends TestCase
{
    private const GOOD_PASSWORD = 'correct horse battery';

    private function xpath(Zend_Form $form): DOMXPath
    {
        $form->setView(new Zend_View());
        $document = new DOMDocument();
        libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="utf-8"?>' . $form->render());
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

    private function resetForm(): Ccsd_User_Form_Accountresetpassword
    {
        return (new Ccsd_User_Form_Accountresetpassword())->setAccount('jdoe', 'jdoe@example.org');
    }

    public function testTheNewPasswordFieldsAreTiedToTheirHelpAndHintNewPasswords(): void
    {
        $xpath = $this->xpath($this->resetForm());

        $password = $this->single($xpath, '//input[@name="PASSWORD"]');
        self::assertSame('password', $password->getAttribute('type'));
        self::assertSame('new-password', $password->getAttribute('autocomplete'));
        self::assertSame('PASSWORD-help', $password->getAttribute('aria-describedby'));
        self::assertSame((string)PasswordPolicy::MAX_LENGTH, $password->getAttribute('maxlength'));
        self::assertSame('1', $password->getAttribute('data-password-toggle'));
        self::assertStringContainsString((string)PasswordPolicy::MIN_LENGTH, $this->single($xpath, '//*[@id="PASSWORD-help"]')->textContent);
        self::assertSame(0, $xpath->query('//input[@name="PASSWORD_VERIFY"]')?->length);
    }

    public function testTheStrengthMeterGetsTheRulesOfTheServerAndTheAccountIdentifiers(): void
    {
        $password = $this->single($this->xpath($this->resetForm()), '//input[@name="PASSWORD"]');

        self::assertSame([
            'minLength' => PasswordPolicy::MIN_LENGTH,
            'minScore' => PasswordPolicy::MIN_SCORE,
            'scoredLength' => PasswordPolicy::SCORED_LENGTH,
            'siteName' => PasswordPolicy::SITE_NAME,
        ], json_decode($password->getAttribute('data-password-rules'), true));
        self::assertSame(['jdoe', 'jdoe@example.org'], json_decode($password->getAttribute('data-password-identifiers'), true));
    }

    public function testTheResetFormGivesTheLoginToPasswordManagersWithoutShowingAField(): void
    {
        $xpath = $this->xpath($this->resetForm());

        $login = $this->single($xpath, '//input[@name="username"]');
        self::assertSame('jdoe', $login->getAttribute('value'));
        self::assertSame('username', $login->getAttribute('autocomplete'));
        self::assertTrue($login->hasAttribute('hidden'));
        self::assertSame('-1', $login->getAttribute('tabindex'));
    }

    public function testTheLoginIsNeverReadFromTheSubmission(): void
    {
        $form = $this->resetForm();
        $form->populate(['username' => 'someone-else']);

        self::assertArrayNotHasKey('username', $form->getValues());
    }

    public function testAFieldInErrorIsFlaggedAndRefersToItsMessages(): void
    {
        $form = $this->resetForm();

        self::assertFalse($form->isValid(['PASSWORD' => 'short', 'token' => 'abc']));
        $xpath = $this->xpath($form);

        $password = $this->single($xpath, '//input[@name="PASSWORD"]');
        self::assertSame('true', $password->getAttribute('aria-invalid'));
        self::assertSame('PASSWORD-help PASSWORD-errors', $password->getAttribute('aria-describedby'));
        self::assertStringContainsString((string)PasswordPolicy::MIN_LENGTH, $this->single($xpath, '//*[@id="PASSWORD-errors"]')->textContent);
    }

    public function testTheResetFormRefusesTheLoginOfTheAccount(): void
    {
        $form = $this->resetForm();
        $form->isValid(['PASSWORD' => 'JDOE@example.org', 'token' => 'abc']);

        self::assertNotEmpty($form->getElement('PASSWORD')?->getMessages());
    }

    public function testTheChangeFormHintsTheCurrentPasswordAndRefusesTheAccountIdentifiers(): void
    {
        $form = (new Ccsd_User_Form_Accountchangepassword())->setAccount('jdoe', 'jdoe@example.org');
        $xpath = $this->xpath($form);

        $previous = $this->single($xpath, '//input[@name="PREVIOUS_PASSWORD"]');
        self::assertSame('current-password', $previous->getAttribute('autocomplete'));
        self::assertSame('PREVIOUS_PASSWORD-help', $previous->getAttribute('aria-describedby'));

        $password = $form->getElement('PASSWORD');
        self::assertNotNull($password);
        self::assertFalse($password->isValid('jdoe@example.org', []));
        self::assertFalse($password->isValid('Password2024!!', []), 'too easy to guess');
        self::assertTrue($password->isValid(self::GOOD_PASSWORD, []));
    }

    public function testTheCreationFormRefusesTheSubmittedLoginAsPassword(): void
    {
        $form = new Ccsd_User_Form_Accountcreate();
        $password = $form->getElement('PASSWORD');
        self::assertNotNull($password);

        self::assertFalse($password->isValid('a-new-login-1', ['USERNAME' => 'a-new-login-1']));
        self::assertTrue($password->isValid(self::GOOD_PASSWORD, ['USERNAME' => 'a-new-login-1']));
        self::assertFalse($password->isValid('seven77', []), 'the former minimum length is not enough anymore');
    }

    public function testTheCreationFormUsesAccessibleHtml5AttributesAndFieldsets(): void
    {
        $form = new Episciences_User_Form_Create();
        $xpath = $this->xpath($form);

        self::assertSame(0, $xpath->query('//input[@name="PASSWORD_VERIFY"]')?->length);

        $username = $this->single($xpath, '//input[@name="USERNAME"]');
        self::assertSame('username', $username->getAttribute('autocomplete'));
        self::assertSame('false', $username->getAttribute('spellcheck'));
        self::assertSame('off', $username->getAttribute('autocapitalize'));
        self::assertSame('required', $username->getAttribute('required'));
        self::assertSame('3', $username->getAttribute('minlength'));
        self::assertSame('USERNAME-help', $username->getAttribute('aria-describedby'));

        $email = $this->single($xpath, '//input[@name="EMAIL"]');
        self::assertSame('email', $email->getAttribute('type'));
        self::assertSame('email', $email->getAttribute('autocomplete'));
        self::assertSame('required', $email->getAttribute('required'));
        self::assertSame('EMAIL-help', $email->getAttribute('aria-describedby'));

        $firstname = $this->single($xpath, '//input[@name="FIRSTNAME"]');
        self::assertSame('given-name', $firstname->getAttribute('autocomplete'));
        self::assertSame('required', $firstname->getAttribute('required'));

        $lastname = $this->single($xpath, '//input[@name="LASTNAME"]');
        self::assertSame('family-name', $lastname->getAttribute('autocomplete'));
        self::assertSame('required', $lastname->getAttribute('required'));

        $bio = $this->single($xpath, '//textarea[@name="BIOGRAPHY"]');
        self::assertSame('700', $bio->getAttribute('maxlength'));
        self::assertSame('5', $bio->getAttribute('rows'));

        self::assertSame(2, $xpath->query('//fieldset')?->length);
        self::assertSame(2, $xpath->query('//fieldset/legend')?->length);
    }

    public function testTheChangePasswordFormDoesNotRequireConfirmingPasswordTwice(): void
    {
        $form = (new Ccsd_User_Form_Accountchangepassword())->setAccount('jdoe', 'jdoe@example.org');
        $xpath = $this->xpath($form);

        self::assertSame(0, $xpath->query('//input[@name="PASSWORD_VERIFY"]')?->length);
        $this->single($xpath, '//input[@name="PASSWORD"]');
        $this->single($xpath, '//input[@name="PREVIOUS_PASSWORD"]');
    }
}
