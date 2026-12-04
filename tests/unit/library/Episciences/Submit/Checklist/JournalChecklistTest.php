<?php

declare(strict_types=1);

namespace unit\library\Episciences\Submit\Checklist;

use Episciences\Submit\Checklist\ChecklistItem;
use Episciences\Submit\Checklist\JournalChecklist;
use PHPUnit\Framework\TestCase;

/**
 * JournalChecklist::hasSameLabelsAs(): a saved list identical to the default list (in the languages
 * of the journal) is not kept.
 *
 * @covers \Episciences\Submit\Checklist\JournalChecklist
 */
final class JournalChecklistTest extends TestCase
{
    public function testSameTextsInTheSameOrderAreTheSameList(): void
    {
        $list = new JournalChecklist([self::item('c_000001', 'A', 'A FR'), self::item(null, 'B', 'B FR')]);

        // Keys ignored, spaces around the texts ignored
        self::assertTrue($list->hasSameLabelsAs([self::item('c_00000a', ' A ', 'A FR'), self::item('c_00000b', 'B', "B FR\n")]));
    }

    public function testAnotherOrderAnotherTextOrAnotherCountIsAnotherList(): void
    {
        $list = new JournalChecklist([self::item('c_000001', 'A', 'A FR'), self::item('c_000002', 'B', 'B FR')]);

        self::assertFalse($list->hasSameLabelsAs([self::item('c_000002', 'B', 'B FR'), self::item('c_000001', 'A', 'A FR')]));
        self::assertFalse($list->hasSameLabelsAs([self::item('c_000001', 'A', 'A FR'), self::item('c_000002', 'B', 'Autre')]));
        self::assertFalse($list->hasSameLabelsAs([self::item('c_000001', 'A', 'A FR')]));
        self::assertFalse($list->hasSameLabelsAs([]));
    }

    public function testCaseMatters(): void
    {
        $list = new JournalChecklist([self::item('c_000001', 'I agree', 'FR')]);

        self::assertFalse($list->hasSameLabelsAs([self::item('c_000001', 'I Agree', 'FR')]));
    }

    /**
     * A journal in one language compares the texts of that language only: the other ones are not
     * typed, so the default list saved unchanged is still the default list.
     */
    public function testOnlyTheGivenLanguagesAreCompared(): void
    {
        $default = new JournalChecklist([self::item('c_000001', 'A', 'A FR')]);

        self::assertTrue($default->hasSameLabelsAs([self::item(null, '', 'A FR')], ['fr']));
        self::assertFalse($default->hasSameLabelsAs([self::item(null, '', 'Autre')], ['fr']));
        self::assertTrue($default->hasSameLabelsAs([self::item(null, 'A', '')], ['en']));
        // both languages by default
        self::assertFalse($default->hasSameLabelsAs([self::item(null, '', 'A FR')]));
    }

    private static function item(?string $key, string $en, string $fr): ChecklistItem
    {
        return new ChecklistItem($key, ['en' => $en, 'fr' => $fr]);
    }
}
