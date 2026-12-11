<?php

declare(strict_types=1);

namespace unit\library\Episciences\Tca\Submission;

use Episciences\Tca\Submission\PaperTitle;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PaperTitleTest extends TestCase
{
    /**
     * @return iterable<string, array{mixed, mixed, string}>
     */
    public static function titles(): iterable
    {
        yield 'single title' => ['  Attention Is All You Need ', null, 'Attention Is All You Need'];
        yield 'language of the paper first' => [['en' => 'English', 'fr' => 'Français'], 'fr', 'Français'];
        yield 'one of the languages of the paper' => [['en' => 'English', 'de' => 'Deutsch'], ['it', 'de'], 'Deutsch'];
        yield 'English when the paper language has no title' => [['fr' => 'Français', 'en' => 'English'], 'it', 'English'];
        yield 'first title otherwise' => [['fr' => 'Français', 'de' => 'Deutsch'], null, 'Français'];
        yield 'titles keyed by position' => [['First', 'Second'], 'en', 'First'];
        yield 'empty titles skipped' => [['en' => '  ', 'fr' => 'Français'], 'en', 'Français'];
        yield 'LaTeX decoded' => ["Caf\\'e", null, 'Café'];
        yield 'no title' => [null, 'en', ''];
        yield 'only empty titles' => [['en' => '', 'fr' => null], null, ''];
    }

    #[DataProvider('titles')]
    public function testChoosesTheTitleSentToTurnitin(mixed $titles, mixed $languages, string $expected): void
    {
        self::assertSame($expected, PaperTitle::choose($titles, $languages));
    }
}
