<?php

declare(strict_types=1);

namespace unit\library\Ccsd\User\Form;

use Ccsd_User_Form_Accountcreate;
use Ccsd_User_Form_Accountedit;
use Ccsd_User_Models_User;
use Episciences\User\Validate\PersonName;
use Episciences\User\Validate\Username;
use Episciences_User_Form_Create;
use Episciences_User_Form_Edit;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Zend_Form;

/**
 * Names and login typed in the account forms: refused with an error on the field, while the user model
 * keeps loading the existing accounts as they are
 */
final class AccountNamesValidationTest extends TestCase
{
    /**
     * @return iterable<string, array{class-string<Zend_Form>, string|null, string}>
     */
    public static function nameFields(): iterable
    {
        yield 'creation, first name' => [Ccsd_User_Form_Accountcreate::class, null, 'FIRSTNAME'];
        yield 'creation, last name' => [Episciences_User_Form_Create::class, null, 'LASTNAME'];
        yield 'edition, first name' => [Ccsd_User_Form_Accountedit::class, null, 'FIRSTNAME'];
        yield 'edition, middle name' => [Episciences_User_Form_Edit::class, 'ccsd', 'MIDDLENAME'];
        yield 'edition, last name' => [Episciences_User_Form_Edit::class, 'ccsd', 'LASTNAME'];
    }

    /**
     * @param class-string<Zend_Form> $formClass
     */
    #[DataProvider('nameFields')]
    public function testNameWithMarkupIsRefusedOnItsField(string $formClass, ?string $subForm, string $field): void
    {
        $form = new $formClass();
        $element = ($subForm === null ? $form : $form->getSubForm($subForm))?->getElement($field);
        self::assertNotNull($element);

        self::assertFalse($element->isValid('<b>Jane</b>'));
        self::assertArrayHasKey(PersonName::INVALID_CHARACTERS, $element->getMessages());

        self::assertTrue($element->isValid(" O'Brien & Co "));
        self::assertSame("O'Brien & Co", $element->getValue());
    }

    public function testMiddleNameStaysOptional(): void
    {
        self::assertTrue((new Ccsd_User_Form_Accountedit())->getElement('MIDDLENAME')?->isValid(''));
    }

    public function testRefusedLoginIsNotSearchedInTheAccounts(): void
    {
        $username = (new Ccsd_User_Form_Accountcreate())->getElement('USERNAME');
        self::assertNotNull($username);

        // the only error: the accounts database, which comes next, is not read
        self::assertFalse($username->isValid("o'brien"));
        self::assertSame([Username::INVALID_CHARACTERS], array_keys($username->getMessages()));

        self::assertFalse($username->isValid('ab'));
        self::assertSame([Username::INVALID_LENGTH], array_keys($username->getMessages()));
    }

    public function testExistingAccountIsLoadedWhateverItsNamesAndLogin(): void
    {
        $user = new Ccsd_User_Models_User(['USERNAME' => "o'b", 'FIRSTNAME' => 'A <B>', 'LASTNAME' => 'C &amp; D']);

        self::assertSame("o'b", $user->getUsername());
        self::assertSame('A <B>', $user->getFirstname());
        self::assertSame('C &amp; D', $user->getLastname());
    }
}
