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

    public function testEscapeForDecodedHtmlBodyEscapesTheQuotesForAnAttribute(): void
    {
        self::assertSame('&amp;quot; onclick=&amp;#039;x&amp;#039;', HtmlBody::escapeForDecodedHtmlBody('" onclick=\'x\''));
    }

    public function testRenderedHtmlIsGivenBackByTheDecodingOfTheSentMail(): void
    {
        $html = '<p title="a &quot;b&quot;">&lt;a href=&#039;x&#039;&gt; &amp;amp; caf&eacute;</p>';

        self::assertSame($html, htmlspecialchars_decode(HtmlBody::keepEntitiesInDecodedHtmlBody($html)));
    }

    public function testEscapeForEditorEscapesOnce(): void
    {
        self::assertSame('&lt;b&gt;O&#039;Brien &amp;amp; &quot;Co&quot;&lt;/b&gt;', HtmlBody::escapeForEditor('<b>O\'Brien &amp; "Co"</b>'));
    }

    public function testOnlyTheTextTagsAreEscapedForTheHtmlBody(): void
    {
        $tags = HtmlBody::escapeTextTagsForDecodedHtmlBody([
            \Episciences_Mail_Tags::TAG_RECIPIENT_SCREEN_NAME => 'A & B',
            \Episciences_Mail_Tags::TAG_SENDER_EMAIL => null,
            \Episciences_Mail_Tags::TAG_PAPER_URL => 'https://example.org/a?b=1&c=2',
            \Episciences_Mail_Tags::TAG_PAPER_RATINGS => '<p><b>report</b></p>',
            \Episciences_Mail_Tags::TAG_ARTICLE_ID => 12,
        ]);

        self::assertSame([
            \Episciences_Mail_Tags::TAG_RECIPIENT_SCREEN_NAME => 'A &amp;amp; B',
            \Episciences_Mail_Tags::TAG_SENDER_EMAIL => '',
            // a link, markup built by the application and an id are not text typed by a user
            \Episciences_Mail_Tags::TAG_PAPER_URL => 'https://example.org/a?b=1&c=2',
            \Episciences_Mail_Tags::TAG_PAPER_RATINGS => '<p><b>report</b></p>',
            \Episciences_Mail_Tags::TAG_ARTICLE_ID => 12,
        ], $tags);
    }

    public function testOnlyTheTextTagsAreEscapedOnceForTheMailEditor(): void
    {
        $tags = HtmlBody::escapeTextTagsForEditor([
            \Episciences_Mail_Tags::TAG_ARTICLE_TITLE => 'A < B',
            \Episciences_Mail_Tags::TAG_PAPER_URL => 'https://example.org/a?b=1&c=2',
        ]);

        self::assertSame([
            \Episciences_Mail_Tags::TAG_ARTICLE_TITLE => 'A &lt; B',
            \Episciences_Mail_Tags::TAG_PAPER_URL => 'https://example.org/a?b=1&c=2',
        ], $tags);
    }

    public function testFromEditorEscapesEachAmpersandAgainOnOneLine(): void
    {
        self::assertSame(
            '<p>&amp;lt;b&amp;gt; &amp;amp;&amp;nbsp;<a href="https://example.org/?a=1&amp;amp;b=2">x</a></p><p>end</p>',
            HtmlBody::fromEditor("<p>&lt;b&gt; &amp;&nbsp;<a href=\"https://example.org/?a=1&amp;b=2\">x</a></p>\n<p>end</p>")
        );
    }

    /**
     * Text of the editor as sent: Sender::send() decodes the HTML body once more than the editor wrote it
     */
    public function testFromEditorKeepsTheHtmlOfTheEditorInTheSentMail(): void
    {
        $editorHtml = '<p>&lt;img src=x&gt; <a href="https://example.org/?a=1&amp;b=2">link</a></p>';

        self::assertSame(
            '<p>&lt;img src=x&gt; <a href="https://example.org/?a=1&amp;b=2">link</a></p>',
            htmlspecialchars_decode(HtmlBody::fromEditor($editorHtml))
        );
    }
}
