<?php

declare(strict_types=1);

namespace unit\library\Episciences\Mail;

use Episciences\Mail\HtmlBody;
use PHPUnit\Framework\TestCase;

/**
 * @covers \Episciences\Mail\HtmlBody
 */
final class HtmlBodyTest extends TestCase
{
    public function testADefaultTemplateIsPlainText(): void
    {
        // the default templates hold inline tags only
        self::assertFalse(HtmlBody::isHtml("Dear %%RECIPIENT_SCREEN_NAME%%,\n<a href=\"%%PAPER_URL%%\"><i>title</i></a>"));
    }

    public function testATemplateSavedByTheEditorIsHtml(): void
    {
        self::assertTrue(HtmlBody::isHtml("<p>Dear,</p>\n<ul>\n<li>item</li>\n</ul>"));
        self::assertTrue(HtmlBody::isHtml('line 1<br>line 2'));
        self::assertTrue(HtmlBody::isHtml('<OL><LI>item</LI></OL>'));
    }

    public function testAnInlineTagStartingLikeABlockTagIsNotHtml(): void
    {
        self::assertFalse(HtmlBody::isHtml('<pre-formatted> <option> <path>'));
    }

    public function testToHtmlConvertsTheLineBreaksOfAPlainText(): void
    {
        self::assertSame("line 1<br />\nline 2", HtmlBody::toHtml("line 1\nline 2"));
    }

    public function testToHtmlLeavesAnHtmlTextAsIs(): void
    {
        $html = "<p>Dear,</p>\n<ul>\n<li>item</li>\n</ul>";

        self::assertSame($html, HtmlBody::toHtml($html));
    }

    public function testRenderAPlainTextTemplate(): void
    {
        self::assertSame(
            'Dear Alice,<br /><br />Your article #12',
            HtmlBody::render("Dear %%NAME%%,\n\nYour article #%%ID%%", ['%%NAME%%' => 'Alice', '%%ID%%' => 12])
        );
    }

    public function testRenderACustomisedTemplateKeepsItsLists(): void
    {
        self::assertSame(
            '<p>Dear Alice,</p><ul><li>sources</li><li>figures</li></ul>',
            HtmlBody::render("<p>Dear %%NAME%%,</p>\n<ul>\n<li>sources</li>\n<li>figures</li>\n</ul>", ['%%NAME%%' => 'Alice'])
        );
    }

    public function testRenderACustomisedTemplateConvertsTheLineBreaksOfAPlainTextValue(): void
    {
        self::assertSame(
            '<p>line 1<br />line 2</p><p><b>report</b></p>',
            HtmlBody::render(
                "<p>%%MESSAGE%%</p>\n%%RATINGS%%",
                ['%%MESSAGE%%' => "line 1\nline 2", '%%RATINGS%%' => "<p><b>report</b></p>"]
            )
        );
    }

    public function testRenderACustomisedTemplateKeepsTheLineBreaksOfAPreformattedBlock(): void
    {
        self::assertSame(
            '<p>Dear Alice,</p><pre class="code">first<br />second</pre><p>end</p>',
            HtmlBody::render("<p>Dear %%NAME%%,</p>\n<pre class=\"code\">first\nsecond</pre>\n<p>end</p>", ['%%NAME%%' => 'Alice'])
        );
    }

    public function testRenderConvertsOnceTheLineBreaksOfAPlainTextValueInAPreformattedBlock(): void
    {
        self::assertSame(
            '<pre>first<br />second</pre>',
            HtmlBody::render('<pre>%%MESSAGE%%</pre>', ['%%MESSAGE%%' => "first\nsecond"])
        );
    }

    public function testToOneLineKeepsTheLineBreaksOfAPreformattedBlockOnly(): void
    {
        self::assertSame(
            '<p>Dear,</p><ul><li>item</li></ul><pre>a<br />b<br />c<br />d</pre><p>end</p>',
            HtmlBody::toOneLine("<p>Dear,</p>\r\n<ul>\n<li>item</li>\n</ul>\n<pre>a\r\nb<br>\nc<br />d</pre>\n<p>end</p>")
        );
    }

    public function testToOneLineHandlesSeveralPreformattedBlocks(): void
    {
        self::assertSame(
            '<pre>a<br />b</pre><p>x</p><PRE class="code">c<br />d</PRE>',
            HtmlBody::toOneLine("<pre>a\nb</pre>\n<p>x</p>\n<PRE class=\"code\">c\rd</PRE>")
        );
    }

    public function testRenderTurnsANullValueIntoAnEmptyText(): void
    {
        self::assertSame('<p>Dear ,</p>', HtmlBody::render('<p>Dear %%NAME%%,</p>', ['%%NAME%%' => null]));
        self::assertSame('Dear ,', HtmlBody::render('Dear %%NAME%%,', ['%%NAME%%' => null]));
    }

    /**
     * @return array<string, array{0: string}> (value typed by a user)
     */
    public static function valuesTypedByAUser(): array
    {
        return [
            'tag' => ['<a href="https://example.org">x</a>'],
            'entity-encoded tag' => ['&lt;img src=x onerror=alert(1)&gt;'],
            'entity-like sequence in an address' => ['a&amp@example.org'],
            'apostrophe and ampersand' => ["O'Brien & Co"],
        ];
    }

    /**
     * Sender::send() decodes the body once (htmlspecialchars_decode()) before the mail client renders it
     *
     * @dataProvider valuesTypedByAUser
     */
    public function testEscapeForDecodedHtmlBodyIsDisplayedAsTypedInTheSentMail(string $value): void
    {
        $sentHtml = htmlspecialchars_decode(HtmlBody::escapeForDecodedHtmlBody($value));

        $dom = new \DOMDocument();
        $dom->loadHTML('<?xml encoding="UTF-8"><p>' . $sentHtml . '</p>', LIBXML_NOERROR);
        $paragraph = $dom->getElementsByTagName('p')->item(0);

        self::assertNotNull($paragraph);
        self::assertCount(1, $paragraph->childNodes);
        self::assertSame(XML_TEXT_NODE, $paragraph->firstChild?->nodeType);
        self::assertSame($value, $paragraph->textContent);
    }
}
