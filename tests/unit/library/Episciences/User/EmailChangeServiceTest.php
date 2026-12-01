<?php

declare(strict_types=1);

namespace unit\library\Episciences\User;

use DateTimeImmutable;
use Episciences\User\EmailChangeAccounts;
use Episciences\User\EmailChangeMailer;
use Episciences\User\EmailChangeService;
use Episciences\User\EmailChangeStatus;
use Episciences\User\Token\AccountTokenRepository;
use Episciences\User\Token\TokenPurpose;
use Episciences_Mail_TemplatesManager;
use Episciences_User;
use PHPUnit\Framework\TestCase;
use unit\library\Episciences\User\Token\UserTokenTestDatabase;
use Zend_Db_Adapter_Abstract;

require_once __DIR__ . '/Token/UserTokenTestDatabase.php';
require_once __DIR__ . '/InMemoryAccounts.php';

/**
 * E-mail address change: requested by the owner, the new address applies only once its link is opened (once,
 * before it expires); the current and former addresses are notified.
 *
 * Tokens are kept in an in-memory SQLite user_token table; accounts and e-mails are stubbed.
 */
final class EmailChangeServiceTest extends TestCase
{
    private const UID = 42;
    private const CURRENT = 'current@example.org';
    private const NEW = 'new@example.org';

    private DateTimeImmutable $now;
    private ?Zend_Db_Adapter_Abstract $db = null;
    private ?AccountTokenRepository $tokens = null;
    private ?InMemoryAccounts $accounts = null;
    /** @var list<array{email: string, type: string}> */
    private array $sent = [];
    /** @var list<string> templates whose sending fails */
    private array $failingTypes = [];
    /** Link token of the last confirmation URL */
    private ?string $lastToken = null;
    /** Link token of the last cancellation URL */
    private ?string $lastCancelToken = null;

    protected function setUp(): void
    {
        if (!extension_loaded('pdo_sqlite')) {
            self::markTestSkipped('pdo_sqlite is required');
        }

        $this->now = new DateTimeImmutable('2026-11-28 10:00:00');
        $this->db = UserTokenTestDatabase::create();
        $this->tokens = new AccountTokenRepository($this->db, fn(): DateTimeImmutable => $this->now);
        $this->accounts = new InMemoryAccounts();
        $this->accounts->add(self::UID, self::CURRENT);
    }

    private function service(): EmailChangeService
    {
        $mailer = new EmailChangeMailer('support@example.org', function (Episciences_User $recipient, string $type): bool {
            $this->sent[] = ['email' => (string)$recipient->getEmail(), 'type' => $type];
            return !in_array($type, $this->failingTypes, true);
        });

        return new EmailChangeService(
            $this->tokens(),
            $mailer,
            $this->accounts(),
            function (string $action, string $token): string {
                if ($action === EmailChangeService::CANCEL_ACTION) {
                    $this->lastCancelToken = $token;
                } else {
                    $this->lastToken = $token;
                }
                return 'https://example.org/user/' . $action . '/token/' . $token;
            }
        );
    }

    private function tokens(): AccountTokenRepository
    {
        self::assertNotNull($this->tokens);
        return $this->tokens;
    }

    private function accounts(): InMemoryAccounts
    {
        self::assertNotNull($this->accounts);
        return $this->accounts;
    }

    private function account(): Episciences_User
    {
        $account = $this->accounts()->load(self::UID);
        self::assertNotNull($account);
        return $account;
    }

    /**
     * Requests a change and returns the link token
     */
    private function requestLink(string $newEmail = self::NEW): string
    {
        self::assertSame(EmailChangeStatus::LINK_SENT, $this->service()->request($this->account(), $newEmail, '203.0.113.7'));
        self::assertNotNull($this->lastToken);
        $this->sent = [];

        return $this->lastToken;
    }

    /**
     * @return list<string> e-mails and templates sent, as "address template"
     */
    private function sentMails(): array
    {
        return array_map(static fn(array $mail): string => $mail['email'] . ' ' . $mail['type'], $this->sent);
    }

    /**
     * @template T
     * @param callable(): T $call
     * @return T
     */
    private function withoutWarnings(callable $call): mixed
    {
        set_error_handler(static fn(): bool => true, E_USER_WARNING);
        try {
            return $call();
        } finally {
            restore_error_handler();
        }
    }

    // ------------------------------------------------------------------ request

    public function testARequestSendsTheLinkToTheNewAddressAndNotifiesTheCurrentOne(): void
    {
        $status = $this->service()->request($this->account(), self::NEW, '203.0.113.7');

        self::assertSame(EmailChangeStatus::LINK_SENT, $status);
        self::assertSame([
            self::NEW . ' ' . Episciences_Mail_TemplatesManager::TYPE_USER_EMAIL_CHANGE_CONFIRMATION,
            self::CURRENT . ' ' . Episciences_Mail_TemplatesManager::TYPE_USER_EMAIL_CHANGE_REQUESTED,
        ], $this->sentMails());
        self::assertSame(self::CURRENT, $this->accounts()->emailOf(self::UID), 'the account is not changed before the link is opened');
        $token = $this->tokens()->find($this->lastToken, TokenPurpose::EMAIL_CHANGE);
        self::assertNotNull($token);
        self::assertSame(self::NEW, $token->email);
    }

    public function testANewRequestIsRefusedWithinAMinute(): void
    {
        $this->requestLink();

        $this->now = $this->now->modify('+30 seconds');
        self::assertSame(EmailChangeStatus::TOO_SOON, $this->service()->request($this->account(), 'other@example.org', null));
        self::assertSame([], $this->sent);

        $this->now = $this->now->modify('+31 seconds');
        self::assertSame(EmailChangeStatus::LINK_SENT, $this->service()->request($this->account(), 'other@example.org', null));
    }

    public function testANewRequestReplacesThePreviousLink(): void
    {
        $first = $this->requestLink();
        $this->now = $this->now->modify('+2 minutes');
        $this->requestLink('other@example.org');

        self::assertSame(EmailChangeStatus::INVALID_LINK, $this->service()->confirm($first)->status);
    }

    public function testALinkThatCouldNotBeSentIsRevoked(): void
    {
        $this->failingTypes = [Episciences_Mail_TemplatesManager::TYPE_USER_EMAIL_CHANGE_CONFIRMATION];

        self::assertSame(EmailChangeStatus::FAILED, $this->service()->request($this->account(), self::NEW, null));
        self::assertSame(EmailChangeStatus::INVALID_LINK, $this->service()->confirm($this->lastToken)->status);
        // no cancellation link either: no request is pending
        self::assertSame([], $this->db?->fetchCol("SELECT id FROM user_token WHERE purpose = 'EMAIL_CHANGE_CANCEL'"));
        // the current address is not told about a link that was not sent
        self::assertSame([self::NEW . ' ' . Episciences_Mail_TemplatesManager::TYPE_USER_EMAIL_CHANGE_CONFIRMATION], array_slice($this->sentMails(), 0, 1));
        self::assertCount(1, $this->sent);
        // and a new request is possible right away
        $this->failingTypes = [];
        self::assertSame(EmailChangeStatus::LINK_SENT, $this->service()->request($this->account(), self::NEW, null));
    }

    public function testAFailedRequestDoesNotRevokeTheLinkOfALaterRequest(): void
    {
        $laterToken = null;
        $mailer = new EmailChangeMailer('support@example.org', function () use (&$laterToken): bool {
            // a later request sends its own link while this one is still waiting for its mail to be sent
            $laterToken = $this->tokens()->issue(self::UID, 'later@example.org', TokenPurpose::EMAIL_CHANGE);
            return false;
        });
        $service = new EmailChangeService($this->tokens(), $mailer, $this->accounts(), static fn(string $action, string $token): string => $token);

        self::assertSame(EmailChangeStatus::FAILED, $service->request($this->account(), self::NEW, null));
        self::assertTrue($service->isValidLink($laterToken));
    }

    public function testAChangeLinkIsNotKeptWithoutItsCancellationLink(): void
    {
        $this->tokens = new class($this->db, fn(): DateTimeImmutable => $this->now) extends AccountTokenRepository {
            public function issue(int $uid, string $email, TokenPurpose $purpose): string
            {
                if ($purpose === TokenPurpose::EMAIL_CHANGE_CANCEL) {
                    throw new \Zend_Db_Exception('DB write error');
                }
                return parent::issue($uid, $email, $purpose);
            }
        };

        try {
            $this->service()->request($this->account(), self::NEW, null);
            self::fail('the database error is reported');
        } catch (\Zend_Db_Exception) {
            self::assertSame([], $this->db?->fetchCol('SELECT id FROM user_token'));
            self::assertSame([], $this->sent);
        }
    }

    public function testAFailedRequestNoticeDoesNotCancelTheLink(): void
    {
        $this->failingTypes = [Episciences_Mail_TemplatesManager::TYPE_USER_EMAIL_CHANGE_REQUESTED];

        $status = $this->withoutWarnings(fn() => $this->service()->request($this->account(), self::NEW, null));

        self::assertSame(EmailChangeStatus::LINK_SENT, $status);
        self::assertTrue($this->service()->isValidLink($this->lastToken));
    }

    // ------------------------------------------------------------- confirmation

    public function testOpeningTheLinkChangesTheAddressAndNotifiesTheFormerOne(): void
    {
        $token = $this->requestLink();

        $confirmation = $this->service()->confirm($token);

        self::assertSame(EmailChangeStatus::CHANGED, $confirmation->status);
        self::assertSame(self::UID, $confirmation->uid);
        self::assertSame(self::NEW, $this->accounts()->emailOf(self::UID));
        self::assertSame([self::CURRENT . ' ' . Episciences_Mail_TemplatesManager::TYPE_USER_EMAIL_CHANGED], $this->sentMails());
    }

    public function testTheLinkWorksOnlyOnce(): void
    {
        $token = $this->requestLink();
        $this->service()->confirm($token);

        self::assertFalse($this->service()->isValidLink($token));
        self::assertSame(EmailChangeStatus::INVALID_LINK, $this->service()->confirm($token)->status);
    }

    public function testAnExpiredLinkIsRefused(): void
    {
        $token = $this->requestLink();
        $this->now = $this->now->modify('+1 day +1 second');

        self::assertFalse($this->service()->isValidLink($token));
        self::assertSame(EmailChangeStatus::INVALID_LINK, $this->service()->confirm($token)->status);
        self::assertSame(self::CURRENT, $this->accounts()->emailOf(self::UID));
    }

    public function testMalformedLinksAreRefused(): void
    {
        foreach ([null, '', 'abc', ['x'], str_repeat('z', 64)] as $token) {
            self::assertFalse($this->service()->isValidLink($token));
            self::assertSame(EmailChangeStatus::INVALID_LINK, $this->service()->confirm($token)->status);
        }
    }

    public function testOtherLinksOfTheAccountAreRevokedOnceChanged(): void
    {
        $passwordToken = $this->tokens()->issue(self::UID, self::CURRENT, TokenPurpose::PASSWORD_RESET);
        $token = $this->requestLink();

        $this->service()->confirm($token);

        self::assertNull($this->tokens()->find($passwordToken, TokenPurpose::PASSWORD_RESET));
    }

    public function testAnAddressTakenInTheMeantimeKeepsTheLinkUsable(): void
    {
        $token = $this->requestLink();
        $this->accounts()->add(7, self::NEW);

        self::assertSame(EmailChangeStatus::ADDRESS_TAKEN, $this->service()->confirm($token)->status);
        self::assertSame(self::CURRENT, $this->accounts()->emailOf(self::UID));
        self::assertSame([], $this->sent);
        self::assertTrue($this->service()->isValidLink($token));
    }

    public function testAFailedSaveKeepsTheLinkUsable(): void
    {
        $token = $this->requestLink();
        $this->accounts()->saveFails = true;

        self::assertSame(EmailChangeStatus::FAILED, $this->service()->confirm($token)->status);
        self::assertTrue($this->service()->isValidLink($token));
        self::assertSame([], $this->sent);
    }

    public function testAThrowingLoadKeepsTheLinkUsable(): void
    {
        $token = $this->requestLink();
        $this->accounts()->loadThrows = new \Zend_Db_Exception('DB read error');

        $confirmation = $this->withoutWarnings(fn() => $this->service()->confirm($token));

        self::assertSame(EmailChangeStatus::FAILED, $confirmation->status);
        self::assertTrue($this->service()->isValidLink($token));
        self::assertSame([], $this->sent);
    }

    public function testAThrowingSaveKeepsTheLinkUsable(): void
    {
        $token = $this->requestLink();
        $this->accounts()->saveThrows = new \Zend_Db_Exception('DB write error');

        $confirmation = $this->withoutWarnings(fn() => $this->service()->confirm($token));

        self::assertSame(EmailChangeStatus::FAILED, $confirmation->status);
        self::assertTrue($this->service()->isValidLink($token));
        self::assertSame([], $this->sent);
    }

    public function testAConcurrentCancelDuringConfirmCannotReportCancelled(): void
    {
        $token = $this->requestLink();
        $cancelStatusDuringSave = null;
        $this->accounts()->onBeforeSave = function () use (&$cancelStatusDuringSave): void {
            $cancelStatusDuringSave = $this->service()->cancel($this->lastCancelToken);
        };

        $confirmation = $this->service()->confirm($token);

        self::assertSame(EmailChangeStatus::CHANGED, $confirmation->status);
        self::assertSame(EmailChangeStatus::INVALID_LINK, $cancelStatusDuringSave);
        self::assertSame(self::NEW, $this->accounts()->emailOf(self::UID));
    }

    public function testACancelBeforeTheConfirmationAppliesWins(): void
    {
        $token = $this->requestLink();
        $cancelStatus = null;
        // the cancellation runs once the confirmation link is consumed, before the address is applied
        $this->accounts()->onLoad = function () use (&$cancelStatus): void {
            $this->accounts()->onLoad = null;
            $cancelStatus = $this->service()->cancel($this->lastCancelToken);
        };

        $confirmation = $this->service()->confirm($token);

        self::assertSame(EmailChangeStatus::CANCELLED, $cancelStatus);
        self::assertSame(EmailChangeStatus::INVALID_LINK, $confirmation->status);
        self::assertSame(self::CURRENT, $this->accounts()->emailOf(self::UID));
        self::assertFalse($this->service()->isValidLink($token));
        self::assertSame([], $this->sent);
    }

    public function testAFailedConfirmationKeepsTheCancellationLinkUsable(): void
    {
        $token = $this->requestLink();
        $this->accounts()->add(7, self::NEW);

        self::assertSame(EmailChangeStatus::ADDRESS_TAKEN, $this->service()->confirm($token)->status);
        self::assertTrue($this->service()->isValidCancelLink($this->lastCancelToken));
        self::assertSame(EmailChangeStatus::CANCELLED, $this->service()->cancel($this->lastCancelToken));
        self::assertFalse($this->service()->isValidLink($token));
    }

    public function testAThrowingSaveKeepsTheCancellationLinkUsable(): void
    {
        $token = $this->requestLink();
        $this->accounts()->saveThrows = new \Zend_Db_Exception('DB write error');

        $this->service()->confirm($token);

        self::assertTrue($this->service()->isValidCancelLink($this->lastCancelToken));
    }

    public function testALinkOfADeletedAccountIsRefused(): void
    {
        $token = $this->requestLink();
        $this->accounts()->remove(self::UID);

        self::assertSame(EmailChangeStatus::INVALID_LINK, $this->service()->confirm($token)->status);
    }

    // ------------------------------------------------------------- cancellation

    public function testTheCurrentAddressCanCancelTheChange(): void
    {
        $token = $this->requestLink();
        self::assertNotNull($this->lastCancelToken);
        $cancelToken = $this->tokens()->find($this->lastCancelToken, TokenPurpose::EMAIL_CHANGE_CANCEL);
        self::assertNotNull($cancelToken);
        self::assertSame(self::CURRENT, $cancelToken->email);

        self::assertTrue($this->service()->isValidCancelLink($this->lastCancelToken));
        self::assertSame(EmailChangeStatus::CANCELLED, $this->service()->cancel($this->lastCancelToken));

        self::assertFalse($this->service()->isValidLink($token));
        self::assertSame(EmailChangeStatus::INVALID_LINK, $this->service()->confirm($token)->status);
        self::assertSame(self::CURRENT, $this->accounts()->emailOf(self::UID));
    }

    public function testACancellationThatCannotRevokeTheChangeKeepsItsLinkUsable(): void
    {
        $this->requestLink();
        $this->tokens = new class($this->db, fn(): DateTimeImmutable => $this->now) extends AccountTokenRepository {
            public function revokeAll(int $uid, TokenPurpose ...$purposes): void
            {
                throw new \Zend_Db_Exception('DB write error');
            }
        };

        self::assertSame(EmailChangeStatus::FAILED, $this->service()->cancel($this->lastCancelToken));
        self::assertTrue($this->service()->isValidCancelLink($this->lastCancelToken));
    }

    public function testTheCancellationLinkWorksOnlyOnce(): void
    {
        $this->requestLink();
        $this->service()->cancel($this->lastCancelToken);

        self::assertFalse($this->service()->isValidCancelLink($this->lastCancelToken));
        self::assertSame(EmailChangeStatus::INVALID_LINK, $this->service()->cancel($this->lastCancelToken));
    }

    public function testTheCancellationLinkNoLongerWorksOnceTheChangeIsConfirmed(): void
    {
        $token = $this->requestLink();
        $this->service()->confirm($token);

        self::assertSame(EmailChangeStatus::INVALID_LINK, $this->service()->cancel($this->lastCancelToken));
        self::assertSame(self::NEW, $this->accounts()->emailOf(self::UID));
    }

    public function testTheCancellationLinkExpiresWithTheChangeLink(): void
    {
        $this->requestLink();
        $this->now = $this->now->modify('+1 day +1 second');

        self::assertFalse($this->service()->isValidCancelLink($this->lastCancelToken));
    }

    public function testACancellationLinkDoesNotConfirmAndAConfirmationLinkDoesNotCancel(): void
    {
        $token = $this->requestLink();

        self::assertSame(EmailChangeStatus::INVALID_LINK, $this->service()->confirm($this->lastCancelToken)->status);
        self::assertSame(EmailChangeStatus::INVALID_LINK, $this->service()->cancel($token));
        self::assertTrue($this->service()->isValidLink($token));
    }

    // ------------------------------------------------------------ administrator

    public function testAnAdministratorChangeNotifiesBothAddresses(): void
    {
        $this->service()->notifyChangedByAdministrator($this->account(), self::CURRENT, self::NEW);

        self::assertSame([
            self::CURRENT . ' ' . Episciences_Mail_TemplatesManager::TYPE_USER_EMAIL_CHANGED_BY_ADMINISTRATOR,
            self::NEW . ' ' . Episciences_Mail_TemplatesManager::TYPE_USER_EMAIL_CHANGED_NEW_ADDRESS,
        ], $this->sentMails());
    }
}
