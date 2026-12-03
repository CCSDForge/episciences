<?php

declare(strict_types=1);

namespace unit\library\Episciences\Submit\Checklist;

use Episciences\Submit\Checklist\ChecklistLabelRenderer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Markdown subset of the checklist statements: bold, italic, http(s) links; everything else is
 * text, nothing typed by a manager can become another HTML element or attribute.
 *
 * @covers \Episciences\Submit\Checklist\ChecklistLabelRenderer
 */
final class ChecklistLabelRendererTest extends TestCase
{
    private ?ChecklistLabelRenderer $renderer = null;

    protected function setUp(): void
    {
        $this->renderer = new ChecklistLabelRenderer();
    }

    public function testPlainTextIsUnchanged(): void
    {
        self::assertSame("I guarantee to be one of this article's authors", $this->renderer->toHtml("I guarantee to be one of this article's authors"));
    }

    public function testBoldAndItalic(): void
    {
        self::assertSame(
            'A <strong>bold</strong>, <em>italic</em>, <em>italic</em> and <em><strong>both</strong></em> text',
            $this->renderer->toHtml('A **bold**, *italic*, _italic_ and ***both*** text')
        );
    }

    public function testHttpLinkOpensInANewTab(): void
    {
        self::assertSame(
            'See <a href="https://journal.example.org/ai?a=1&amp;b=2" target="_blank" rel="noreferrer noopener">our <strong>rules</strong></a>',
            $this->renderer->toHtml('See [our **rules**](https://journal.example.org/ai?a=1&b=2)')
        );
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function unsafeInputs(): array
    {
        return [
            'script' => ['<script>alert(1)</script>', '&lt;script&gt;alert(1)&lt;/script&gt;'],
            'image tag' => ['<img src=x onerror=alert(1)>', '&lt;img src=x onerror=alert(1)&gt;'],
            'javascript link' => ['[click](javascript:alert(1))', 'click'],
            'data link' => ['[click](data:text/html;base64,PHNjcmlwdD4=)', 'click'],
            'relative link' => ['[page](/page)', 'page'],
            'mailto link' => ['[mail](mailto:a@example.org)', 'mail'],
            'markdown image' => ['![an image](https://example.org/i.png) after', 'an image after'],
            'attribute in link title' => ['[t](https://example.org "x\" onclick=\"alert(1)")', '<a href="https://example.org" target="_blank" rel="noreferrer noopener">t</a>'],
            'less than' => ['less than <30 pages & more', 'less than &lt;30 pages &amp; more'],
        ];
    }

    #[DataProvider('unsafeInputs')]
    public function testUnsafeInputIsText(string $markdown, string $html): void
    {
        self::assertSame($html, $this->renderer->toHtml($markdown));
    }

    public function testBlockSyntaxStaysText(): void
    {
        // Inline syntax only: no heading, list, quote or paragraph inside the <label>
        self::assertSame('# Title', $this->renderer->toHtml('# Title'));
        self::assertSame('1. I agree', $this->renderer->toHtml('1. I agree'));
        self::assertSame('&gt; quote', $this->renderer->toHtml('> quote'));
        self::assertSame('code', $this->renderer->toHtml('`code`'));
    }

    public function testTextWithoutMarks(): void
    {
        self::assertSame(
            "I'm <the> author of the AI policy, see our rules",
            $this->renderer->toText("I'm <the> author of the **AI policy**, see [our rules](https://example.org)")
        );
    }

    public function testInvalidLinks(): void
    {
        self::assertSame([], $this->renderer->invalidLinks('See [rules](https://example.org) and [more](http://example.org/a)'));
        self::assertSame(
            ['javascript:alert(1)', '/page', 'mailto:a@example.org'],
            $this->renderer->invalidLinks('[a](javascript:alert(1)) [b](/page) [c](mailto:a@example.org)')
        );
        // Address not typed yet after "Insert a link"
        self::assertSame(['https://'], $this->renderer->invalidLinks('[artificial intelligence](https://) tools'));
    }
}
