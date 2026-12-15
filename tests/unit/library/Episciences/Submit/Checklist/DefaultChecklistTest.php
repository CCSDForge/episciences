<?php

declare(strict_types=1);

namespace unit\library\Episciences\Submit\Checklist;

use Episciences\Submit\Checklist\ChecklistItem;
use Episciences\Submit\Checklist\DefaultChecklist;
use PHPUnit\Framework\TestCase;
use Zend_Translate;

/**
 * Default (platform) checklist: form elements unchanged, pre-filled texts in EN and FR.
 *
 * @covers \Episciences\Submit\Checklist\DefaultChecklist
 */
final class DefaultChecklistTest extends TestCase
{
    private const AUTHOR_FR = "Je certifie être l'auteur de cet article, ou être mandaté par l'un des auteurs";
    private const AUTHOR_EN = 'I confirm that I am an author of this article.';
    private const PUBLISHED_FR = 'Je certifie ne pas avoir publié/soumis cet article ailleurs';

    public function testElementsKeepTheCurrentNamesAndLabels(): void
    {
        $elements = (new DefaultChecklist($this->translator()))->elements();

        self::assertSame(
            [
                ['name' => 'disclaimer1', 'label' => self::AUTHOR_FR],
                ['name' => 'disclaimer2', 'label' => self::PUBLISHED_FR],
            ],
            $elements
        );
    }

    public function testPrefillContainsThePlatformItemsInOrder(): void
    {
        $items = (new DefaultChecklist($this->translator()))->toPrefill();

        self::assertCount(2, $items);
        self::assertSame(self::AUTHOR_FR, $items[0]->getLabel('fr'));
        self::assertSame(self::PUBLISHED_FR, $items[1]->getLabel('fr'));
    }

    public function testPrefillTranslatesEnglishFromTheTranslator(): void
    {
        $items = (new DefaultChecklist($this->translator()))->toPrefill();

        self::assertSame(self::AUTHOR_EN, $items[0]->getLabel('en'));
    }

    public function testPrefillItemsHaveNoKeyAndNonEmptyTexts(): void
    {
        foreach ((new DefaultChecklist($this->translator()))->toPrefill() as $item) {
            self::assertInstanceOf(ChecklistItem::class, $item);
            self::assertNull($item->key);
            self::assertNotSame('', $item->getLabel('en'));
            self::assertNotSame('', $item->getLabel('fr'));
        }
    }

    public function testUntranslatedLabelFallsBackToTheFrenchKey(): void
    {
        $items = (new DefaultChecklist($this->translator()))->toPrefill();

        self::assertSame(self::PUBLISHED_FR, $items[1]->getLabel('en'));
    }

    public function testDefaultsToTheApplicationTranslator(): void
    {
        self::assertCount(2, (new DefaultChecklist())->toPrefill());
    }

    /**
     * Real translator (array adapter), not a mock.
     */
    private function translator(): Zend_Translate
    {
        return new Zend_Translate([
            'adapter' => Zend_Translate::AN_ARRAY,
            'content' => [self::AUTHOR_FR => self::AUTHOR_EN],
            'locale' => 'en',
        ]);
    }
}
