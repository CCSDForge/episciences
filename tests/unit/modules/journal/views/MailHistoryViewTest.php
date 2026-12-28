<?php

declare(strict_types=1);

namespace unit\modules\journal\views;

use DOMDocument;
use Episciences\Mail\HtmlBody;
use Episciences_Mail;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Zend_Registry;
use Zend_Translate;
use Zend_View;

/**
 * Detail of a mail of the history (administratemail/view.phtml): the body is shown as in the mail that was sent
 */
final class MailHistoryViewTest extends TestCase
{
    /** Length of a quoted-printable line: every position of an entity on a line is covered */
    private const LINE_LENGTH = 76;

    private mixed $previousTranslate = null;

    protected function setUp(): void
    {
        $this->previousTranslate = Zend_Registry::isRegistered('Zend_Translate') ? Zend_Registry::get('Zend_Translate') : null;
        Zend_Registry::set('Zend_Translate', new Zend_Translate(['adapter' => 'array', 'content' => ['x' => 'x'], 'locale' => 'fr']));
    }

    protected function tearDown(): void
    {
        if ($this->previousTranslate !== null) {
            Zend_Registry::set('Zend_Translate', $this->previousTranslate);
        } else {
            Zend_Registry::getInstance()->offsetUnset('Zend_Translate');
        }
    }

    /**
     * @return array<string, array{string, string}> HTML of the mail editor, text shown
     */
    public static function editorTexts(): array
    {
        return [
            'accented letter as an entity' => ['&eacute;t&eacute;', 'été'],
            'ampersand' => ['A &amp; B', 'A & B'],
            'markup typed as text' => ['&lt;b&gt;text&lt;/b&gt;', '<b>text</b>'],
            'entity typed as text' => ['&amp;eacute;', '&eacute;'],
            'UTF-8 letter' => ['été', 'été'],
            'text that looks like quoted-printable' => ['a=3Db', 'a=3Db'],
        ];
    }

    #[DataProvider('editorTexts')]
    public function testTheTextIsShownAsWrittenWhateverItsPosition(string $html, string $expected): void
    {
        for ($offset = 0; $offset <= self::LINE_LENGTH; $offset++) {
            $padding = str_repeat('x', $offset);

            self::assertSame(
                $padding . $expected,
                $this->shownParagraph(HtmlBody::fromEditor("<p>$padding$html</p>")),
                "Text at position $offset"
            );
        }
    }

    public function testAMailWithoutBodyIsShownEmpty(): void
    {
        self::assertSame('', (new Episciences_Mail('UTF-8'))->toArray(true)['bodyHtml']);
    }

    /**
     * @param string $content body stored in the mail log
     */
    private function shownParagraph(string $content): string
    {
        $mail = new Episciences_Mail('UTF-8');
        $mail->setFrom('journal@example.org');
        $mail->setReplyTo('journal@example.org');
        $mail->addTo('author@example.org');
        $mail->setSubject('Subject');
        $mail->setBodyHtml($content);

        $view = new Zend_View();
        $view->setScriptPath(APPLICATION_PATH . '/modules/journal/views/scripts/');
        $view->addHelperPath(dirname(APPLICATION_PATH) . '/library/Episciences/View/Helper', 'Episciences_View_Helper_');
        $view->mail = $mail->toArray(true);

        $dom = new DOMDocument();
        self::assertTrue($dom->loadHTML(
            '<?xml encoding="UTF-8"><body>' . $view->render('administratemail/view.phtml') . '</body>',
            LIBXML_NOERROR
        ));
        $paragraphs = $dom->getElementsByTagName('p');
        self::assertSame(1, $paragraphs->length);

        return (string)$paragraphs->item(0)?->textContent;
    }
}
