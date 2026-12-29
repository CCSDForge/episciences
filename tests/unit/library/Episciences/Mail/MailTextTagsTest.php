<?php

declare(strict_types=1);

namespace unit\library\Episciences\Mail;

use DOMDocument;
use DOMElement;
use Episciences\Mail\HtmlBody;
use Episciences_Editor;
use Episciences_Mail;
use Episciences_Mail_Tags;
use Episciences_Volume;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Text tags (names, usernames, addresses, title… Episciences_Mail_Tags::TEXT_TAGS) of every mail: escaped for the
 * HTML body by Episciences_Mail::replaceTags(), raw in the subject, and kept as text by the mail editor of a window.
 * Episciences_Mail_Sender::send() decodes the HTML body once more than it is written.
 */
final class MailTextTagsTest extends TestCase
{
    /**
     * @return array<string, array{string}>
     */
    public static function valuesTypedByAUser(): array
    {
        return [
            // a screen name goes through strip_tags(): markup survives as entities
            'entity-encoded link' => ['&lt;a href="https:&#47;&#47;example.org"&gt;Click here'],
            'tag' => ['<a href="https://example.org">Name</a>'],
            'quote leaving an attribute' => ['x" onmouseover="alert(1)'],
            'apostrophe and ampersand' => ["O'Brien & Co"],
            'accented name' => ['Élodie Durand'],
        ];
    }

    #[DataProvider('valuesTypedByAUser')]
    public function testEveryTextTagStaysTextInTheSentMail(string $value): void
    {
        $mail = $this->mailWithTextTags($value);
        $mail->setRawBody(implode('', array_map(
            static fn(string $tag): string => "<p>$tag</p>",
            Episciences_Mail_Tags::TEXT_TAGS
        )));

        self::assertSame(
            array_fill(0, count(Episciences_Mail_Tags::TEXT_TAGS), $value),
            self::paragraphTexts(self::sentHtmlBody($mail))
        );
    }

    /**
     * The subject is plain text: its values are not escaped (an entity of a value is decoded by
     * Episciences_Mail_Sender::send(), as before, and shown as text by the mail client)
     *
     * @return array<string, array{string}>
     */
    public static function subjectValues(): array
    {
        return [
            'tag' => ['<a href="https://example.org">Name</a>'],
            'quote' => ['x" onmouseover="alert(1)'],
            'apostrophe and ampersand' => ["O'Brien & Co"],
            'accented name' => ['Élodie Durand'],
        ];
    }

    #[DataProvider('subjectValues')]
    public function testTheSubjectGetsTheRawValues(string $value): void
    {
        $mail = $this->mailWithTextTags($value);
        $mail->setSubject(implode(' | ', Episciences_Mail_Tags::TEXT_TAGS));
        $expected = implode(' | ', array_fill(0, count(Episciences_Mail_Tags::TEXT_TAGS), $value));

        self::assertSame($expected, $mail->getDecodedSubject());
        // the mail file written by Episciences_Mail::write(), read by Episciences_Mail_Sender::send()
        $xml = simplexml_load_string('<mail><subject>' . htmlspecialchars($mail->getDecodedSubject()) . '</subject></mail>');
        self::assertNotFalse($xml);
        self::assertSame($expected, htmlspecialchars_decode((string)$xml->subject));
    }

    #[DataProvider('valuesTypedByAUser')]
    public function testATextTagInAnAttributeOfACustomTemplateStaysInTheAttribute(string $value): void
    {
        $mail = new Episciences_Mail('UTF-8');
        $mail->addTag(Episciences_Mail_Tags::TAG_RECIPIENT_FULL_NAME, $value);
        $mail->addTag(Episciences_Mail_Tags::TAG_PAPER_URL, 'https://example.org/paper?id=1&lang=en');
        $mail->setRawBody('<p><a title="%%RECIPIENT_FULL_NAME%%" href="%%PAPER_URL%%">paper</a></p>');

        $link = self::singleLink(self::sentHtmlBody($mail));

        self::assertSame(['title', 'href'], array_map(static fn($attribute): string => $attribute->name, iterator_to_array($link->attributes, false)));
        self::assertSame($value, $link->getAttribute('title'));
        self::assertSame('https://example.org/paper?id=1&lang=en', $link->getAttribute('href'));
    }

    public function testTheOtherTagsAreNotEscaped(): void
    {
        $mail = new Episciences_Mail('UTF-8');
        $mail->addTag(Episciences_Mail_Tags::TAG_PAPER_URL, 'https://example.org/paper?id=1&lang=en');
        $mail->setRawBody('<div>%%PAPER_URL%%</div>');

        self::assertSame('<div>https://example.org/paper?id=1&lang=en</div>', self::sentHtmlBody($mail));
    }

    /**
     * Text of a window prefilled by the server (HtmlBody::escapeTextTagsForEditor()), loaded by the mail editor,
     * posted back (HtmlBody::fromEditor()), then sent with the tags left in the message
     */
    #[DataProvider('valuesTypedByAUser')]
    public function testANamePrefilledInTheMailEditorStaysTextInTheSentMail(string $value): void
    {
        $prefilled = HtmlBody::render(
            "<p>Dear %%RECIPIENT_SCREEN_NAME%%,</p>\n<p>%%SENDER_FULL_NAME%%</p>",
            HtmlBody::escapeTextTagsForEditor([Episciences_Mail_Tags::TAG_RECIPIENT_SCREEN_NAME => $value])
        );

        $mail = new Episciences_Mail('UTF-8');
        $mail->addTag(Episciences_Mail_Tags::TAG_SENDER_FULL_NAME, $value);
        $mail->setRawBody(HtmlBody::fromEditor(self::editedByTheMailEditor($prefilled)));

        self::assertSame(["Dear $value,", $value], self::paragraphTexts(self::sentHtmlBody($mail)));
    }

    /**
     * Lost login mail: the usernames, one per line as built by UserDefaultController::sendLostLoginEmail(), rendered
     * with the default template. Each line is shown as typed: escaped once, line breaks kept.
     */
    #[DataProvider('valuesTypedByAUser')]
    public function testTheUsernameListOfTheLostLoginMailStaysTextLineByLine(string $value): void
    {
        $notValidated = " (Vous n'avez pas encore validé ce compte par le courriel de validation)";
        $mail = new Episciences_Mail('UTF-8');
        $mail->addTag(
            Episciences_Mail_Tags::TAG_MAIL_ACCOUNT_USERNAME_LIST,
            "- $value\n- jdoe$notValidated\n"
        );
        $mail->setTemplate(dirname(__DIR__, 5) . '/application/languages/en/emails', 'user_lost_login.phtml');

        $lines = self::linesOfPlainTextBody(self::sentHtmlBody($mail));

        $first = array_search("- $value", $lines, true);
        self::assertIsInt($first, 'the username is shown as typed, on its own line');
        self::assertSame("- jdoe$notValidated", $lines[$first + 1] ?? null);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function templatesWithARefusalReason(): array
    {
        return [
            'default template, plain text' => ["Reason:\n%%REFUSAL_REASON%%\n--"],
            'template customised by a journal, HTML' => ['Reason:<br>%%REFUSAL_REASON%%<br>--'],
        ];
    }

    /**
     * Reason typed on several lines in the refusal form of an invitation: each line is shown as typed
     */
    #[DataProvider('templatesWithARefusalReason')]
    public function testTheRefusalReasonStaysTextAndKeepsItsLineBreaks(string $template): void
    {
        $mail = new Episciences_Mail('UTF-8');
        $mail->addTag(Episciences_Mail_Tags::TAG_REFUSAL_REASON, "I'm away & busy\r\n\r\nn < 3 &lt;b&gt;");
        $mail->setRawBody($template);

        self::assertSame(
            ['Reason:', "I'm away & busy", '', 'n < 3 &lt;b&gt;', '--'],
            self::linesOfPlainTextBody(self::sentHtmlBody($mail))
        );
    }

    /**
     * Screen names of the volume editors (Episciences_Volume::formatEditors()) in the copy editing mail
     */
    #[DataProvider('valuesTypedByAUser')]
    public function testTheVolumeEditorsStayText(string $value): void
    {
        $volume = new Episciences_Volume();
        $editor = self::editorNamed($value);
        $volume->setEditors([$editor, self::editorNamed('Élodie Durand')]);
        $volume->markEditorsLoaded();

        $mail = new Episciences_Mail('UTF-8');
        $mail->addTag(Episciences_Mail_Tags::TAG_VOLUME_EDITORS, $volume->formatEditors());
        $mail->setRawBody('<p>%%VOLUME_EDITORS%%</p>');

        // the screen name as stored (Episciences_User::setScreenName() strips the tags)
        self::assertSame([$editor->getScreenName() . ', Élodie Durand'], self::paragraphTexts(self::sentHtmlBody($mail)));
    }

    /**
     * Text tags prefilled by the server in the mail editor of a window (PapersManager::getStatusFormsTemplates()),
     * posted back as written: shown as typed in the sent mail
     *
     * @return array<string, array{string, string}>
     */
    public static function prefilledTagsAndValues(): array
    {
        $cases = [];
        $tags = [
            Episciences_Mail_Tags::TAG_VOLUME_EDITORS,
            Episciences_Mail_Tags::TAG_VOLUME_NAME,
            Episciences_Mail_Tags::TAG_VOLUME_NUMBER,
            Episciences_Mail_Tags::TAG_VOLUME_YEAR,
            Episciences_Mail_Tags::TAG_REVIEW_NAME,
            Episciences_Mail_Tags::TAG_VOL_BIBLIOG_REF,
            Episciences_Mail_Tags::TAG_SECTION_NAME,
            Episciences_Mail_Tags::TAG_RECIPIENT_SCREEN_NAME,
        ];
        foreach ($tags as $tag) {
            foreach (self::valuesTypedByAUser() as $label => [$value]) {
                $cases["$tag, $label"] = [$tag, $value];
            }
        }

        return $cases;
    }

    #[DataProvider('prefilledTagsAndValues')]
    public function testATextTagPrefilledInTheMailEditorIsEscapedOnce(string $tag, string $value): void
    {
        $prefilled = HtmlBody::render("<p>$tag</p>", HtmlBody::escapeTextTagsForEditor([$tag => $value]));

        $mail = new Episciences_Mail('UTF-8');
        $mail->setRawBody(HtmlBody::fromEditor(self::editedByTheMailEditor($prefilled)));

        self::assertSame([$value], self::paragraphTexts(self::sentHtmlBody($mail)));
    }

    private static function editorNamed(string $screenName): Episciences_Editor
    {
        $editor = new Episciences_Editor();
        $editor->setScreenName($screenName);

        return $editor;
    }

    private function mailWithTextTags(string $value): Episciences_Mail
    {
        $mail = new Episciences_Mail('UTF-8');
        foreach (Episciences_Mail_Tags::TEXT_TAGS as $tag) {
            $mail->addTag($tag, $value);
        }

        return $mail;
    }

    /**
     * HTML body as sent: the mail file written by Episciences_Mail::write(), decoded by Episciences_Mail_Sender::send()
     */
    private static function sentHtmlBody(Episciences_Mail $mail): string
    {
        $xml = simplexml_load_string('<mail><bodyHtml>' . $mail->getBody() . '</bodyHtml></mail>');
        self::assertNotFalse($xml);

        return htmlspecialchars_decode((string)$xml->bodyHtml);
    }

    /**
     * The mail editor parses the HTML and serializes it again: its text is escaped once
     */
    private static function editedByTheMailEditor(string $html): string
    {
        $body = self::body($html);
        $edited = '';
        foreach ($body->childNodes as $node) {
            $edited .= $body->ownerDocument?->saveHTML($node);
        }

        return $edited;
    }

    /**
     * The text of each paragraph of $html, which must hold only paragraphs of text (no injected element)
     *
     * @return list<string>
     */
    private static function paragraphTexts(string $html): array
    {
        $texts = [];
        foreach (self::body($html)->childNodes as $paragraph) {
            self::assertInstanceOf(DOMElement::class, $paragraph);
            self::assertSame('p', $paragraph->nodeName);
            self::assertSame(1, $paragraph->childNodes->length, 'no element injected in the paragraph');
            self::assertSame(XML_TEXT_NODE, $paragraph->firstChild?->nodeType);
            $texts[] = $paragraph->textContent;
        }

        return $texts;
    }

    /**
     * The lines of a plain text template rendered as HTML (separated by <br>), which must hold only text and <br>
     * (no injected element)
     *
     * @return list<string>
     */
    private static function linesOfPlainTextBody(string $html): array
    {
        $lines = [''];
        foreach (self::body($html)->childNodes as $node) {
            if ($node->nodeType === XML_TEXT_NODE) {
                $lines[array_key_last($lines)] .= $node->textContent;
                continue;
            }
            self::assertSame('br', $node->nodeName, 'no element injected in the body');
            $lines[] = '';
        }

        return array_map('trim', $lines);
    }

    private static function singleLink(string $html): DOMElement
    {
        $links = self::body($html)->getElementsByTagName('a');
        self::assertCount(1, $links);
        $link = $links->item(0);
        self::assertInstanceOf(DOMElement::class, $link);

        return $link;
    }

    private static function body(string $html): DOMElement
    {
        $dom = new DOMDocument();
        $dom->loadHTML('<?xml encoding="UTF-8"><body>' . $html . '</body>', LIBXML_NOERROR);
        $body = $dom->getElementsByTagName('body')->item(0);
        self::assertInstanceOf(DOMElement::class, $body);

        return $body;
    }
}
