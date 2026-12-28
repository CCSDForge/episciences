<?php

declare(strict_types=1);

namespace unit\library\Episciences\User\Validate;

use Ccsd_Form;
use Ccsd_User_Form_Accountedit;
use Episciences\User\Validate\SupportedCharacters;
use Episciences_User_Form_Edit;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SupportedCharactersTest extends TestCase
{
    /**
     * @return array<string, array{mixed, bool}>
     */
    public static function valueProvider(): array
    {
        return [
            'empty'         => ['', true],
            'accents'       => ['Éléonore Nuñez-Łukasiewicz', true],
            'cyrillic'      => ['Софья Ковалевская', true],
            'chinese'       => ['华罗庚', true],
            'emoji'         => ['Ada 🔬', false],
            'invalid UTF-8' => ["Ada\xE9", false],
            'array'         => [['Ada'], false],
        ];
    }

    #[DataProvider('valueProvider')]
    public function testIsValid(mixed $value, bool $expected): void
    {
        $validator = new SupportedCharacters();

        self::assertSame($expected, $validator->isValid($value));
        self::assertSame($expected ? [] : [SupportedCharacters::UNSUPPORTED], $validator->getErrors());
    }

    public function testAttachSkipsTheNextValidatorsOfARefusedField(): void
    {
        $form = new Ccsd_Form();
        $form->addElement('text', 'USERNAME');
        $form->addElement('text', 'BIOGRAPHY');
        SupportedCharacters::attach($form);
        $form->getElement('USERNAME')?->addValidator('Alnum');

        self::assertFalse($form->isValid(['USERNAME' => 'ada 🔬', 'BIOGRAPHY' => '🔬']));
        self::assertSame([SupportedCharacters::UNSUPPORTED], $form->getElement('USERNAME')?->getErrors());
        self::assertFalse($form->getElement('BIOGRAPHY')?->hasErrors());
    }

    public function testAccountFormShowsTheErrorOnTheField(): void
    {
        $form = new Ccsd_User_Form_Accountedit();
        $form->isValid(['FIRSTNAME' => 'Ada 🔬', 'LASTNAME' => 'Lovelace']);

        self::assertSame([SupportedCharacters::UNSUPPORTED], $form->getElement('FIRSTNAME')?->getErrors());
        self::assertSame('true', $form->getElement('FIRSTNAME')?->getAttrib('aria-invalid'));
        self::assertFalse($form->getElement('LASTNAME')?->hasErrors());
    }

    public function testProfileFormChecksTheDisplayedName(): void
    {
        $form = new Episciences_User_Form_Edit(['UID' => 1]);
        $screenName = $form->getSubForm('episciences')?->getElement('SCREEN_NAME');

        self::assertFalse($screenName?->isValid('Ada 🔬'));
        self::assertTrue($screenName?->isValid('Ada Lovelace'));
    }
}
