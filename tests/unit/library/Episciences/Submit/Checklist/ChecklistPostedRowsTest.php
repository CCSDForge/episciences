<?php

declare(strict_types=1);

namespace unit\library\Episciences\Submit\Checklist;

use Episciences\Submit\Checklist\ChecklistPostedRows;
use PHPUnit\Framework\TestCase;

/**
 * Rows posted by the admin page, converted for ChecklistValidator.
 *
 * @covers \Episciences\Submit\Checklist\ChecklistPostedRows
 */
final class ChecklistPostedRowsTest extends TestCase
{
    public function testNothingPostedGivesNoRow(): void
    {
        self::assertSame([], ChecklistPostedRows::toRaw(null));
        self::assertSame([], ChecklistPostedRows::toRaw('items'));
    }

    public function testRowsAreConvertedInOrder(): void
    {
        $raw = ChecklistPostedRows::toRaw([
            ['key' => 'c_000001', 'en' => 'First', 'fr' => 'Premier'],
            ['key' => '', 'en' => 'Second', 'fr' => 'Second FR'],
        ]);

        self::assertSame([
            ['key' => 'c_000001', 'labels' => ['en' => 'First', 'fr' => 'Premier']],
            ['key' => null, 'labels' => ['en' => 'Second', 'fr' => 'Second FR']],
        ], $raw);
    }

    public function testRowsWithTwoEmptyTextsAreDropped(): void
    {
        $raw = ChecklistPostedRows::toRaw([
            ['key' => 'c_000001', 'en' => ' ', 'fr' => ''],
            ['key' => '', 'en' => '', 'fr' => ''],
            ['key' => '', 'en' => 'Kept', 'fr' => ''],
        ]);

        self::assertSame([['key' => null, 'labels' => ['en' => 'Kept', 'fr' => '']]], $raw);
    }

    public function testMalformedValuesAreLeftToTheValidator(): void
    {
        $raw = ChecklistPostedRows::toRaw([
            'not a row',
            ['key' => ['c_000001'], 'en' => ['array'], 'fr' => 'Texte'],
        ]);

        self::assertSame([['key' => null, 'labels' => ['en' => ['array'], 'fr' => 'Texte']]], $raw);
    }
}
