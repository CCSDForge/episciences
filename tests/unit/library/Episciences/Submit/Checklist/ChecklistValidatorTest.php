<?php

declare(strict_types=1);

namespace unit\library\Episciences\Submit\Checklist;

use Episciences\Submit\Checklist\ChecklistValidator;
use PHPUnit\Framework\TestCase;

/**
 * ChecklistValidator: only the texts of the languages of the journal are required.
 *
 * @covers \Episciences\Submit\Checklist\ChecklistValidator
 */
final class ChecklistValidatorTest extends TestCase
{
    /**
     * @dataProvider journalLanguagesProvider
     * @param list<string> $journalLanguages
     * @param list<string> $expected
     */
    public function testTheLanguagesOfTheChecklistAreThoseOfTheJournal(array $journalLanguages, array $expected): void
    {
        self::assertSame($expected, ChecklistValidator::locales($journalLanguages));
    }

    /**
     * @return array<string, array{list<string>, list<string>}>
     */
    public static function journalLanguagesProvider(): array
    {
        return [
            'French only' => [['fr'], ['fr']],
            'English only' => [['en'], ['en']],
            // in the order of the editor, whatever the order saved by the journal
            'both' => [['fr', 'en'], ['en', 'fr']],
            // no saved languages (or outside a web request): both, as the interface
            'none' => [[], ['en', 'fr']],
            'another language only' => [['de'], ['en', 'fr']],
        ];
    }

    public function testAJournalInFrenchDoesNotTypeTheEnglishText(): void
    {
        $result = (new ChecklistValidator(requiredLocales: ['fr']))->validate([
            ['key' => null, 'labels' => ['en' => '', 'fr' => 'Je certifie']],
        ], null);

        self::assertSame([], $result['errors']);
        self::assertNotNull($result['checklist']);
        self::assertSame(['en' => '', 'fr' => 'Je certifie'], $result['checklist']->items[0]->labels);
    }

    public function testAJournalInFrenchMustTypeTheFrenchText(): void
    {
        $result = (new ChecklistValidator(requiredLocales: ['fr']))->validate([
            ['key' => null, 'labels' => ['en' => 'I confirm', 'fr' => ' ']],
        ], null);

        self::assertNull($result['checklist']);
        self::assertSame([['message' => ChecklistValidator::ERROR_LABEL_REQUIRED['fr'], 'item' => 1]], $result['errors']);
    }

    public function testAJournalInEnglishDoesNotTypeTheFrenchText(): void
    {
        $result = (new ChecklistValidator(requiredLocales: ['en']))->validate([
            ['key' => null, 'labels' => ['en' => 'I confirm']],
        ], null);

        self::assertSame([], $result['errors']);
        self::assertSame(['en' => 'I confirm', 'fr' => ''], $result['checklist']?->items[0]->labels);
    }

    public function testByDefaultBothTextsAreRequired(): void
    {
        $result = (new ChecklistValidator())->validate([
            ['key' => null, 'labels' => ['en' => 'I confirm', 'fr' => '']],
        ], null);

        self::assertNull($result['checklist']);
        self::assertSame([['message' => ChecklistValidator::ERROR_LABEL_REQUIRED['fr'], 'item' => 1]], $result['errors']);
    }

    /**
     * A text typed in a language the journal does not use is still checked (here a link that
     * is not http): it is saved and shown if the journal adds that language.
     */
    public function testATextOfAnotherLanguageIsStillChecked(): void
    {
        $result = (new ChecklistValidator(requiredLocales: ['fr']))->validate([
            ['key' => null, 'labels' => ['en' => '[x](javascript:alert(1))', 'fr' => 'Je certifie']],
        ], null);

        self::assertNull($result['checklist']);
        self::assertSame([['message' => ChecklistValidator::ERROR_LABEL_INVALID_LINK['en'], 'item' => 1]], $result['errors']);
    }
}
