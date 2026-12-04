<?php

declare(strict_types=1);

namespace unit\library\Episciences\Submit\Checklist;

use Episciences\Submit\Checklist\ChecklistItem;
use PHPUnit\Framework\TestCase;

/**
 * ChecklistItem::getLabel(): text shown to the authors in the language of the interface.
 *
 * @covers \Episciences\Submit\Checklist\ChecklistItem
 */
final class ChecklistItemTest extends TestCase
{
    public function testTheTextOfTheAskedLanguage(): void
    {
        $item = new ChecklistItem('c_000001', ['en' => 'EN', 'fr' => 'FR']);

        self::assertSame('FR', $item->getLabel('fr'));
        self::assertSame('EN', $item->getLabel('en'));
    }

    public function testAnotherLanguageGetsTheEnglishText(): void
    {
        self::assertSame('EN', (new ChecklistItem('c_000001', ['en' => 'EN', 'fr' => 'FR']))->getLabel('de'));
    }

    /**
     * A journal in one language leaves the other text empty: if it adds that language later, the
     * authors see the existing text, not an empty checkbox.
     */
    public function testAnEmptyTextGivesTheTextOfTheOtherLanguage(): void
    {
        self::assertSame('FR', (new ChecklistItem('c_000001', ['en' => '', 'fr' => 'FR']))->getLabel('en'));
        self::assertSame('FR', (new ChecklistItem('c_000001', ['en' => '', 'fr' => 'FR']))->getLabel('de'));
        self::assertSame('EN', (new ChecklistItem('c_000001', ['en' => 'EN', 'fr' => '']))->getLabel('fr'));
    }

    public function testNoTextAtAll(): void
    {
        self::assertSame('', (new ChecklistItem(null, ['en' => '', 'fr' => '']))->getLabel('fr'));
    }
}
