<?php

declare(strict_types=1);

namespace unit\library\Episciences\User;

use DateTimeImmutable;
use Episciences\User\PasswordChangeMailer;
use Episciences_Mail_Tags;
use Episciences_Mail_TemplatesManager;
use Episciences_User;
use PHPUnit\Framework\TestCase;
use Zend_Exception;

/**
 * Notice of a password change, sent to the address of the account
 */
final class PasswordChangeMailerTest extends TestCase
{
    private const SUPPORT = 'support@journal.example.org';
    private const LOST_PASSWORD = 'https://journal.example.org/user/lostpassword';

    /** @var list<array{email: string, type: string, tags: array<string, string>}> */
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
                $this->sent[] = ['email' => (string)$recipient->getEmail(), 'type' => $type, 'tags' => $tags];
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

    public function testAnUnknownIpAddressIsShownAsADash(): void
    {
        $this->mailer()->notifyChanged($this->account(), null);

        self::assertSame('-', $this->sent[0]['tags'][Episciences_Mail_Tags::TAG_REQUEST_IP]);
    }

    public function testASendingFailureIsReportedWithoutStoppingTheChange(): void
    {
        $this->sendFailure = new Zend_Exception('SMTP unavailable');
        $warnings = [];
        set_error_handler(static function (int $level, string $message) use (&$warnings): bool {
            $warnings[] = $message;
            return true;
        }, E_USER_WARNING);

        try {
            $sent = $this->mailer()->notifyChanged($this->account(), '192.0.2.10');
        } finally {
            restore_error_handler();
        }

        self::assertFalse($sent);
        self::assertCount(1, $warnings);
        self::assertStringContainsString('SMTP unavailable', $warnings[0]);
    }

    public function testTheTemplateIsAnAutomaticUserTemplateWithItsTags(): void
    {
        $type = Episciences_Mail_TemplatesManager::TYPE_USER_PASSWORD_CHANGED;

        self::assertContains($type, Episciences_Mail_TemplatesManager::AUTOMATIC_TEMPLATES);
        self::assertContains(Episciences_Mail_Tags::TAG_LOST_PASSWORD_LINK, Episciences_Mail_TemplatesManager::user_password_changed_tags);
    }
}
