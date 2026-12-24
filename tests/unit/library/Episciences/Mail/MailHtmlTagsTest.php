<?php

declare(strict_types=1);

namespace unit\library\Episciences\Mail;

use DOMDocument;
use DOMElement;
use Episciences\Mail\HtmlBody;
use Episciences_Comment;
use Episciences_Mail;
use Episciences_Mail_Tags;
use Episciences_Rating_Criterion;
use Episciences_Rating_Report;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Zend_View;

/**
 * Tags holding the filtered HTML of a comment or of a review report (Episciences_Mail_Tags::HTML_TAGS): in the sent mail, their markup is
 * kept and their text is shown as in the comment. Episciences_Mail_Sender::send() decodes the HTML body once more than
 * it is written.
 */
final class MailHtmlTagsTest extends TestCase
{
    /**
     * @return array<string, array{string}> message as posted by the comment form
     */
    public static function comments(): array
    {
        return [
            'formatted text' => ['<p>See <strong>section 2</strong> and <em>figure 3</em>.</p><p>Thanks</p>'],
            'link with a query string' => ['<p><a href="https://example.org/?id=1&amp;copy=2&amp;lang=en">paper</a></p>'],
            'special characters' => ['<p>n &lt; 3 &amp; m &gt; 4, "caf&eacute;" d\'été</p>'],
            'plain text' => ['n < 3 & m > 4'],
        ];
    }

    #[DataProvider('comments')]
    public function testTheCommentIsTheSameInTheSentMail(string $posted): void
    {
        $message = self::messageOf($posted);

        foreach (Episciences_Mail_Tags::HTML_TAGS as $tag) {
            $mail = new Episciences_Mail('UTF-8');
            $mail->addTag($tag, $message);
            $mail->setRawBody("<div>$tag</div>");

            self::assertSame(self::normalized("<div>$message</div>"), self::normalized(self::sentHtmlBody($mail)), $tag);
        }
    }

    /**
     * @return array<string, array{string, string}> text escaped once in the HTML of the comment, text shown
     */
    public static function escapedTexts(): array
    {
        return [
            'markup shown as text' => ['&lt;b&gt;text&lt;/b&gt;', '<b>text</b>'],
            'entity shown as text' => ['&amp;eacute; &amp;lt;', '&eacute; &lt;'],
            'ampersand followed by letters' => ['R&amp;D &amp;copy', 'R&D &copy'],
        ];
    }

    #[DataProvider('escapedTexts')]
    public function testTheTextOfTheCommentStaysText(string $escapedText, string $shownText): void
    {
        foreach (Episciences_Mail_Tags::HTML_TAGS as $tag) {
            $mail = new Episciences_Mail('UTF-8');
            $mail->addTag($tag, "<p>$escapedText</p>");
            $mail->setRawBody("<div>$tag</div>");

            $body = self::body(self::sentHtmlBody($mail));
            self::assertSame($shownText, $body->textContent, $tag);
            self::assertSame(0, $body->getElementsByTagName('b')->length, $tag);
        }
    }

    public function testTheLineBreaksOfAPlainTextCommentAreKeptInTheDefaultTemplate(): void
    {
        $mail = $this->mailWithDefaultTemplate(self::messageOf("n < 3\nR&D"), self::messageOf('<p>Done &amp; <strong>checked</strong></p>'));

        $html = self::sentHtmlBody($mail);

        self::assertMatchesRegularExpression('~n &lt; 3<br ?/?>R&amp;D<br~', $html);
        self::assertStringContainsString('<p>Done &amp; <strong>checked</strong></p>', $html);
    }

    public function testTheLineBreaksOfAPlainTextCommentAreKeptInACustomTemplate(): void
    {
        $mail = new Episciences_Mail('UTF-8');
        $mail->addTag(Episciences_Mail_Tags::TAG_COMMENT, self::messageOf("n < 3\nR&D"));
        $mail->setRawBody("<p>Comment:</p>\n<div>%%COMMENT%%</div>");

        self::assertMatchesRegularExpression('~<div>n &lt; 3<br ?/?>R&amp;D</div>~', self::sentHtmlBody($mail));
    }

    /**
     * Report as rendered for the mail sent to the editors when a review is completed
     */
    public function testTheReviewReportIsTheSameInTheSentMail(): void
    {
        $criterion = new Episciences_Rating_Criterion([
            'id' => 1,
            'type' => Episciences_Rating_Criterion::TYPE_CRITERION,
            'labels' => ['en' => 'Opinion'],
            'comment_setting' => true,
        ]);
        $report = new Episciences_Rating_Report();
        $report->setCriteria([$criterion]);
        // values of the rating form: the comment is filtered
        $report->populate(['comment_1' => '<p>n &lt; 3 &amp; <strong>R&amp;D</strong></p>']);

        $view = new Zend_View();
        $view->setScriptPath(APPLICATION_PATH . '/modules/journal/views/scripts');
        $view->assign(['report' => $report, 'locale' => 'en']);
        $rendered = $view->render('partials/paper_report_mail_version.phtml');
        self::assertStringContainsString('<p>n &lt; 3 &amp; <strong>R&amp;D</strong></p>', $rendered);

        $mail = new Episciences_Mail('UTF-8');
        $mail->addTag(Episciences_Mail_Tags::TAG_PAPER_RATING, $rendered);
        $mail->setTemplate(dirname(__DIR__, 5) . '/application/languages/en/emails', 'paper_reviewed_editor_copy.phtml');

        self::assertStringContainsString('<p>n &lt; 3 &amp; <strong>R&amp;D</strong></p>', self::sentHtmlBody($mail));
    }

    public function testTheSubjectGetsTheRawValue(): void
    {
        $mail = new Episciences_Mail('UTF-8');
        $mail->addTag(Episciences_Mail_Tags::TAG_COMMENT, 'R&amp;D');
        $mail->setSubject('%%COMMENT%%');

        self::assertSame('R&amp;D', $mail->getDecodedSubject());
    }

    /**
     * A comment prefilled in the mail editor is already HTML: only the posted text is escaped (HtmlBody::fromEditor())
     */
    public function testACommentPrefilledInTheMailEditorIsNotEscapedTwice(): void
    {
        $tags = [Episciences_Mail_Tags::TAG_COMMENT => '<p>R&amp;D</p>'];
        $prefilled = HtmlBody::render('<div>%%COMMENT%%</div>', HtmlBody::escapeTextTagsForEditor($tags));

        $mail = new Episciences_Mail('UTF-8');
        $mail->setRawBody(HtmlBody::fromEditor($prefilled));

        self::assertSame('<div><p>R&amp;D</p></div>', self::sentHtmlBody($mail));
    }

    public function testAMissingMessageIsEmpty(): void
    {
        $mail = new Episciences_Mail('UTF-8');
        $mail->addTag(Episciences_Mail_Tags::TAG_COMMENT, (new Episciences_Comment())->getMessage());
        $mail->setRawBody('<div>%%COMMENT%%</div>');

        self::assertSame('<div></div>', self::sentHtmlBody($mail));
    }

    private function mailWithDefaultTemplate(string $comment, string $answer): Episciences_Mail
    {
        $mail = new Episciences_Mail('UTF-8');
        $mail->addTag(Episciences_Mail_Tags::TAG_COMMENT, $comment);
        $mail->addTag(Episciences_Mail_Tags::TAG_ANSWER, $answer);
        $mail->setTemplate(dirname(__DIR__, 5) . '/application/languages/en/emails', 'paper_comment_answer_reviewer_copy.phtml');

        return $mail;
    }

    private static function messageOf(string $posted): string
    {
        return (string)(new Episciences_Comment())->setMessage($posted)->getMessage();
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
     * The HTML as a mail client reads it
     */
    private static function normalized(string $html): string
    {
        $body = self::body($html);

        return (string)$body->ownerDocument?->saveHTML($body);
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
