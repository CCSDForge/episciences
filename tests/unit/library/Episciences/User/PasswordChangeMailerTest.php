<?php

declare(strict_types=1);

namespace unit\library\Episciences\User;

use DateTimeImmutable;
use Episciences\User\PasswordChangeMailer;
use Episciences_Mail_Tags;
use Episciences_Mail_TemplatesManager;
use Episciences_User;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\TestCase;
use Zend_Exception;
use Zend_Registry;

/**
 * Notice of a password change, sent to the address of the account
 */
final class PasswordChangeMailerTest extends TestCase
{
    private const SUPPORT = 'support@journal.example.org';
    private const LOST_PASSWORD = 'https://journal.example.org/user/lostpassword';

    /** @var list<array{email: string, type: string, tags: array<string, string>, screenName: string, username: string, recipient: Episciences_User}> */
    private array $sent = [];
    private ?Zend_Exception $sendFailure = null;

    private function mailer(): PasswordChangeMailer
    {
        return new PasswordChangeMailer(
            self::SUPPORT,
            self::LOST_PASSWORD,
            function (Episciences_User $recipient, string $type, array $tags): bool {
                if ($this->sendFailure !== null) {
                    throw $this->sendFailure;
                }
                $this->sent[] = [
                    'email' => (string)$recipient->getEmail(),
                    'type' => $type,
                    'tags' => $tags,
                    'screenName' => $recipient->getScreenName(),
                    'username' => (string)$recipient->getUsername(),
                    'recipient' => $recipient,
                ];
                return true;
            },
            static fn(): DateTimeImmutable => new DateTimeImmutable('2026-11-28 14:05:00', new \DateTimeZone('UTC'))
        );
    }

    private function account(): Episciences_User
    {
        return new Episciences_User(['UID' => 42, 'EMAIL' => 'someone@example.org', 'USERNAME' => 'someone']);
    }

    public function testTheNoticeGoesToTheAccountAddressWithTheDetailsOfTheChange(): void
    {
        self::assertTrue($this->mailer()->notifyChanged($this->account(), '192.0.2.10'));

        self::assertCount(1, $this->sent);
        self::assertSame('someone@example.org', $this->sent[0]['email']);
        self::assertSame(Episciences_Mail_TemplatesManager::TYPE_USER_PASSWORD_CHANGED, $this->sent[0]['type']);
        self::assertSame([
            Episciences_Mail_Tags::TAG_ACTION_DATE => '2026-11-28',
            Episciences_Mail_Tags::TAG_ACTION_TIME => '14:05 UTC',
            Episciences_Mail_Tags::TAG_REQUEST_IP => '192.0.2.10',
            Episciences_Mail_Tags::TAG_LOST_PASSWORD_LINK => self::LOST_PASSWORD,
            Episciences_Mail_Tags::TAG_SUPPORT_EMAIL => self::SUPPORT,
        ], $this->sent[0]['tags']);
    }

    public function testTheDisplayValuesOfTheAccountStayTextOnceTheHtmlBodyIsDecoded(): void
    {
        $account = $this->account();
        $account->setScreenName('&lt;a href="https://evil.example"&gt;x&lt;/a&gt;');
        $account->setUsername('<b>someone</b>');
        $storedScreenName = $account->getScreenName();

        $this->mailer()->notifyChanged($account, '192.0.2.10');

        // the recipient holds the raw values: Episciences_Mail::replaceTags() escapes them for the HTML body
        self::assertSame($storedScreenName, $this->sent[0]['screenName']);
        self::assertSame('<b>someone</b>', $this->sent[0]['username']);
        self::assertSame([$storedScreenName, '<b>someone</b>'], self::sentRecipientTexts($this->sent[0]['recipient']));
        self::assertSame('<b>someone</b>', $account->getUsername(), 'the account itself is not changed');
    }

    public function testAnUnknownIpAddressIsShownAsADash(): void
    {
        $this->mailer()->notifyChanged($this->account(), null);

        self::assertSame('-', $this->sent[0]['tags'][Episciences_Mail_Tags::TAG_REQUEST_IP]);
    }

    public function testASendingFailureIsReportedWithoutStoppingTheChange(): void
    {
        $this->sendFailure = new Zend_Exception('SMTP unavailable');
        $handler = new TestHandler();
        $hadLogger = Zend_Registry::isRegistered('appLogger');
        $previousLogger = $hadLogger ? Zend_Registry::get('appLogger') : null;
        Zend_Registry::set('appLogger', new Logger('test', [$handler]));

        try {
            $sent = $this->mailer()->notifyChanged($this->account(), '192.0.2.10');
        } finally {
            if ($hadLogger) {
                Zend_Registry::set('appLogger', $previousLogger);
            } else {
                Zend_Registry::getInstance()->offsetUnset('appLogger');
            }
        }

        self::assertFalse($sent);
        self::assertTrue($handler->hasWarningThatContains('SMTP unavailable'));
    }

    public function testTheTemplateIsAnAutomaticUserTemplateWithItsTags(): void
    {
        $type = Episciences_Mail_TemplatesManager::TYPE_USER_PASSWORD_CHANGED;

        self::assertContains($type, Episciences_Mail_TemplatesManager::AUTOMATIC_TEMPLATES);
        self::assertContains(Episciences_Mail_Tags::TAG_LOST_PASSWORD_LINK, Episciences_Mail_TemplatesManager::user_password_changed_tags);
    }

    /**
     * HTML body of a mail sent to $recipient (Episciences_Mail_Send::sendMailFromReview() calls setTo()), as
     * Episciences_Mail_Sender::send() sends it: the mail file written by Episciences_Mail::write(), decoded once more
     *
     * @return list<string> text of the paragraphs holding the screen name and the username
     */
    private static function sentRecipientTexts(Episciences_User $recipient): array
    {
        $mail = new \Episciences_Mail('UTF-8');
        $mail->setTo($recipient);
        $mail->setRawBody('<p>%%RECIPIENT_SCREEN_NAME%%</p><p>%%RECIPIENT_USERNAME%%</p>');
        $xml = simplexml_load_string('<mail><bodyHtml>' . $mail->getBody() . '</bodyHtml></mail>');
        self::assertNotFalse($xml);

        $dom = new \DOMDocument();
        $dom->loadHTML('<?xml encoding="UTF-8"><body>' . htmlspecialchars_decode((string)$xml->bodyHtml) . '</body>', LIBXML_NOERROR);
        $texts = [];
        foreach ($dom->getElementsByTagName('p') as $paragraph) {
            self::assertSame(1, $paragraph->childNodes->length, 'no element injected in the paragraph');
            $texts[] = (string)$paragraph->textContent;
        }

        return $texts;
    }
}
