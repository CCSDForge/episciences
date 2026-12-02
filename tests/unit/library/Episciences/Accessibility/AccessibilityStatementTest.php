<?php

declare(strict_types=1);

namespace unit\library\Episciences\Accessibility;

use Episciences\Accessibility\AccessibilityStatement;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AccessibilityStatementTest extends TestCase
{
    /**
     * @return array<string, array{string|null, string}>
     */
    public static function localeProvider(): array
    {
        return [
            'French' => ['fr', 'fr'],
            'French with region' => ['fr_FR', 'fr'],
            'English' => ['en', 'en'],
            'unsupported language falls back to English' => ['de', 'en'],
            'no locale falls back to English' => [null, 'en'],
        ];
    }

    #[DataProvider('localeProvider')]
    public function testLanguageFor(?string $locale, string $expected): void
    {
        self::assertSame($expected, (new AccessibilityStatement())->languageFor($locale));
    }

    public function testFrenchStatementIsRenderedAsHtml(): void
    {
        $html = (new AccessibilityStatement())->toHtml('fr');

        self::assertStringContainsString('<h2>État de conformité</h2>', $html);
        self::assertStringContainsString('<a href="mailto:a11y@episciences.org">', $html);
    }

    public function testEnglishStatementIsRenderedAsHtml(): void
    {
        $html = (new AccessibilityStatement())->toHtml('en');

        self::assertStringContainsString('<h2>', $html);
        self::assertStringContainsString('<a href="mailto:a11y@episciences.org">', $html);
    }

    public function testRawHtmlAndUnsafeLinksAreRemoved(): void
    {
        $html = (new AccessibilityStatement(__DIR__ . '/fixtures'))->toHtml('en');

        self::assertStringContainsString('<h2>Statement</h2>', $html);
        self::assertStringNotContainsString('<script', $html);
        self::assertStringNotContainsString('javascript:', $html);
        self::assertStringContainsString('<a href="mailto:a11y@example.org">contact</a>', $html);
    }

    public function testExternalLinksOpenSafelyInANewTabAnnouncedToScreenReaders(): void
    {
        $html = (new AccessibilityStatement(__DIR__ . '/fixtures'))->toHtml('en', '(new tab)');

        self::assertStringContainsString(
            '<a rel="noopener noreferrer" target="_blank" href="https://example.org/page">external<span class="sr-only"> (new tab)</span></a>',
            $html
        );
        self::assertStringContainsString('<a href="/page">relative</a>', $html);
        self::assertStringContainsString('<a href="mailto:a11y@example.org">contact</a>', $html);
    }

    public function testNewTabNoticeIsEscaped(): void
    {
        $html = (new AccessibilityStatement(__DIR__ . '/fixtures'))->toHtml('en', '<b>&</b>');

        self::assertStringContainsString('<span class="sr-only"> &lt;b&gt;&amp;&lt;/b&gt;</span>', $html);
    }

    public function testMissingFileGivesEmptyHtml(): void
    {
        self::assertSame('', (new AccessibilityStatement(__DIR__ . '/missing'))->toHtml('fr'));
    }
}
