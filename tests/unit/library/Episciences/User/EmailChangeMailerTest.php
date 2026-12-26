<?php

declare(strict_types=1);

namespace unit\library\Episciences\User;

use DateTimeImmutable;
use Episciences\User\EmailChangeMailer;
use Episciences_Mail_Tags;
use Episciences_Mail_TemplatesManager;
use Episciences_User;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\TestCase;
use Zend_Exception;
use Zend_Registry;

/**
 * E-mails of an e-mail address change: each one goes to the right address, on behalf of the account,
 * without changing the account itself.
 */
final class EmailChangeMailerTest extends TestCase
{
    private const CURRENT = 'current@example.org';
    private const NEW = 'new@example.org';
    private const SUPPORT = 'support@journal.example.org';

    /** @var list<array{email: string, type: string, tags: array<string, string>, langueid: ?string, screenName: string, username: string, recipient: Episciences_User}> */
    private array $sent = [];
    private bool $sendResult = true;
    private ?Zend_Exception $sendFailure = null;

    private function mailer(): EmailChangeMailer
    {
        return new EmailChangeMailer(
            self::SUPPORT,
            function (Episciences_User $recipient, string $type, array $tags): bool {
                if ($this->sendFailure !== null) {
                    throw $this->sendFailure;
                }
                $this->sent[] = [
                    'email' => (string)$recipient->getEmail(),
                    'type' => $type,
                    'tags' => $tags,
                    'langueid' => $recipient->getLangueid(),
                    'screenName' => $recipient->getScreenName(),
                    'username' => (string)$recipient->getUsername(),
                    'recipient' => $recipient,
                ];
                return $this->sendResult;
            },
            static fn(): DateTimeImmutable => new DateTimeImmutable('2026-11-28 14:05:00', new \DateTimeZone('UTC'))
        );
    }

    private function account(): Episciences_User
    {
        $account = new Episciences_User(['UID' => 42, 'EMAIL' => self::CURRENT, 'USERNAME' => 'someone']);
        $account->setLangueid('en');

        return $account;
    }

    public function testTheConfirmationLinkGoesToTheNewAddressWithoutChangingTheAccount(): void
    {
        $account = $this->account();

        self::assertTrue($this->mailer()->sendConfirmationLink($account, self::NEW, 'https://example.org/user/confirmemailchange/token/abc', 86400));

        self::assertCount(1, $this->sent);
        self::assertSame(self::NEW, $this->sent[0]['email']);
        self::assertSame(Episciences_Mail_TemplatesManager::TYPE_USER_EMAIL_CHANGE_CONFIRMATION, $this->sent[0]['type']);
        self::assertSame('https://example.org/user/confirmemailchange/token/abc', $this->sent[0]['tags'][Episciences_Mail_Tags::TAG_TOKEN_VALIDATION_LINK]);
        // sent in the language of the account, with the validity of the link in that language
        self::assertSame('en', $this->sent[0]['langueid']);
        self::assertSame('1 day', $this->sent[0]['tags'][Episciences_Mail_Tags::TAG_LINK_VALIDITY]);
        self::assertSame(self::CURRENT, $account->getEmail());
    }

    public function testTheRequestNoticeGoesToTheCurrentAddressWithTheDateAndIp(): void
    {
        self::assertTrue($this->mailer()->notifyRequested($this->account(), self::NEW, '203.0.113.7', 'https://example.org/user/cancelemailchange/token/c'));

        self::assertSame(self::CURRENT, $this->sent[0]['email']);
        self::assertSame(Episciences_Mail_TemplatesManager::TYPE_USER_EMAIL_CHANGE_REQUESTED, $this->sent[0]['type']);
        self::assertSame([
            Episciences_Mail_Tags::TAG_NEW_EMAIL => self::NEW,
            Episciences_Mail_Tags::TAG_ACTION_DATE => '2026-11-28',
            Episciences_Mail_Tags::TAG_ACTION_TIME => '14:05 UTC',
            Episciences_Mail_Tags::TAG_REQUEST_IP => '203.0.113.7',
            Episciences_Mail_Tags::TAG_CANCEL_LINK => 'https://example.org/user/cancelemailchange/token/c',
            Episciences_Mail_Tags::TAG_SUPPORT_EMAIL => self::SUPPORT,
        ], $this->sent[0]['tags']);
    }

    public function testAnUnknownIpIsShownAsADash(): void
    {
        $this->mailer()->notifyRequested($this->account(), self::NEW, null, 'https://example.org/c');

        self::assertSame('-', $this->sent[0]['tags'][Episciences_Mail_Tags::TAG_REQUEST_IP]);
    }

    public function testTheChangeNoticeGoesToTheFormerAddress(): void
    {
        $account = $this->account();
        $account->setEmail(self::NEW);

        self::assertTrue($this->mailer()->notifyChanged($account, self::CURRENT, self::NEW));

        self::assertSame(self::CURRENT, $this->sent[0]['email']);
        self::assertSame(Episciences_Mail_TemplatesManager::TYPE_USER_EMAIL_CHANGED, $this->sent[0]['type']);
        self::assertSame(self::CURRENT, $this->sent[0]['tags'][Episciences_Mail_Tags::TAG_FORMER_EMAIL]);
        self::assertSame(self::SUPPORT, $this->sent[0]['tags'][Episciences_Mail_Tags::TAG_SUPPORT_EMAIL]);
        self::assertSame(self::NEW, $account->getEmail());
    }

    public function testAnAdministratorChangeNotifiesBothAddresses(): void
    {
        self::assertTrue($this->mailer()->notifyChangedByAdministrator($this->account(), self::CURRENT, self::NEW));

        self::assertSame(
            [
                [self::CURRENT, Episciences_Mail_TemplatesManager::TYPE_USER_EMAIL_CHANGED_BY_ADMINISTRATOR],
                [self::NEW, Episciences_Mail_TemplatesManager::TYPE_USER_EMAIL_CHANGED_NEW_ADDRESS],
            ],
            array_map(static fn(array $mail): array => [$mail['email'], $mail['type']], $this->sent)
        );
        // no IP address in a notice of an administrator change
        self::assertArrayNotHasKey(Episciences_Mail_Tags::TAG_REQUEST_IP, $this->sent[0]['tags']);
    }

    public function testAnAdministratorChangeReportsAFailedNoticeButSendsTheOther(): void
    {
        $this->sendResult = false;

        self::assertFalse($this->mailer()->notifyChangedByAdministrator($this->account(), self::CURRENT, self::NEW));
        self::assertCount(2, $this->sent);
    }

    public function testASendingErrorIsReportedAsNotSent(): void
    {
        $this->sendFailure = new Zend_Exception('SMTP down');
        $handler = new TestHandler();
        $hadLogger = Zend_Registry::isRegistered('appLogger');
        $previousLogger = $hadLogger ? Zend_Registry::get('appLogger') : null;
        Zend_Registry::set('appLogger', new Logger('test', [$handler]));

        try {
            $sent = $this->mailer()->sendConfirmationLink($this->account(), self::NEW, 'https://example.org/x', 3600);
        } finally {
            if ($hadLogger) {
                Zend_Registry::set('appLogger', $previousLogger);
            } else {
                Zend_Registry::getInstance()->offsetUnset('appLogger');
            }
        }

        self::assertFalse($sent);
        self::assertTrue($handler->hasWarningThatContains('SMTP down'));
    }

    public function testTheJournalSupportAddressIsPreferredWhenValid(): void
    {
        self::assertSame('help@journal.org', EmailChangeMailer::resolveSupportEmail(' help@journal.org ', 'support@platform.org'));
        self::assertSame('support@platform.org', EmailChangeMailer::resolveSupportEmail('', 'support@platform.org'));
        self::assertSame('support@platform.org', EmailChangeMailer::resolveSupportEmail(false, 'support@platform.org'));
        self::assertSame('support@platform.org', EmailChangeMailer::resolveSupportEmail(null, 'support@platform.org'));
        self::assertSame('support@platform.org', EmailChangeMailer::resolveSupportEmail('not an address', 'support@platform.org'));
    }

    /**
     * @return array<string, array{int, string, string}>
     */
    public static function durationProvider(): array
    {
        return [
            'one day' => [86400, 'fr', '1 jour'],
            'days' => [7 * 86400, 'fr', '7 jours'],
            'hours' => [86400 + 3600, 'fr', '25 heures'],
            'one hour' => [3600, 'en', '1 hour'],
            'hours in English' => [48 * 3600 + 3600, 'en', '49 hours'],
            'days in English' => [2 * 86400, 'en', '2 days'],
            'minutes' => [90 * 60, 'en', '90 minutes'],
            'seconds rounded down' => [3600 + 30, 'fr', '60 minutes'],
            'less than a minute' => [10, 'fr', '1 minute'],
            'other language' => [86400, 'de', '1 day'],
            'regional French' => [3600, 'fr_FR', '1 heure'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('durationProvider')]
    public function testTheLinkValidityIsWrittenInTheLanguageOfTheAccount(int $seconds, string $locale, string $expected): void
    {
        self::assertSame($expected, EmailChangeMailer::formatDuration($seconds, $locale));
    }

    public function testEntityEncodedMarkupInScreenNameRemainsPlainTextAfterSenderDecoding(): void
    {
        $account = $this->account();
        $account->setScreenName('&lt;a href="https://evil.example"&gt;Click&lt;/a&gt;');
        $storedScreenName = $account->getScreenName();

        $this->mailer()->sendConfirmationLink($account, self::NEW, 'https://example.org/confirm', 3600);

        // the recipient holds the raw value: Episciences_Mail::replaceTags() escapes it for the HTML body
        self::assertSame($storedScreenName, $this->sent[0]['screenName']);
        self::assertSame([$storedScreenName, 'someone'], self::sentRecipientTexts($this->sent[0]['recipient']));
        // The original account instance is untouched
        self::assertSame($storedScreenName, $account->getScreenName());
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
