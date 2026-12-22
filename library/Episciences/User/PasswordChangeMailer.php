<?php

declare(strict_types=1);

namespace Episciences\User;

use Closure;
use DateTimeImmutable;
use Episciences\AppRegistry;
use Episciences_Mail_Send;
use Episciences_Mail_Tags;
use Episciences_Mail_TemplatesManager;
use Episciences_User;
use Zend_Exception;

/**
 * Notice sent to the address of an account when its password has been changed (from the profile or with a reset
 * link), in the language of the account: the owner learns about a change that was not made by them, and how to
 * take the account back.
 */
class PasswordChangeMailer
{
    /** @var Closure(Episciences_User, string, array<string, string>): bool */
    private Closure $send;

    /** @var Closure(): DateTimeImmutable */
    private Closure $clock;

    /**
     * @param string $supportEmail address given to report a change that was not made by the account owner
     *                             (see EmailChangeMailer::resolveSupportEmail())
     * @param string $lostPasswordUrl page to request a password reset link
     * @param ?Closure(Episciences_User, string, array<string, string>): bool $send defaults to Episciences_Mail_Send::sendMailFromReview()
     * @param ?Closure(): DateTimeImmutable $clock defaults to the current time
     */
    public function __construct(
        private readonly string $supportEmail,
        private readonly string $lostPasswordUrl,
        ?Closure $send = null,
        ?Closure $clock = null
    ) {
        $this->send = $send ?? static fn(Episciences_User $recipient, string $type, array $tags): bool
            => Episciences_Mail_Send::sendMailFromReview($recipient, $type, $tags);
        $this->clock = $clock ?? static fn(): DateTimeImmutable => new DateTimeImmutable();
    }

    /**
     * @param ?string $requestIp IP address the password was changed from
     * @return bool false when the notice could not be sent
     */
    public function notifyChanged(Episciences_User $account, ?string $requestIp): bool
    {
        $now = ($this->clock)();
        $tags = [
            Episciences_Mail_Tags::TAG_ACTION_DATE => $now->format('Y-m-d'),
            Episciences_Mail_Tags::TAG_ACTION_TIME => $now->format('H:i T'),
            Episciences_Mail_Tags::TAG_REQUEST_IP => $requestIp ?? '-',
            Episciences_Mail_Tags::TAG_LOST_PASSWORD_LINK => $this->lostPasswordUrl,
            Episciences_Mail_Tags::TAG_SUPPORT_EMAIL => $this->supportEmail,
        ];

        try {
            return ($this->send)(MailRecipient::of($account), Episciences_Mail_TemplatesManager::TYPE_USER_PASSWORD_CHANGED, $tags);
        } catch (Zend_Exception $e) {
            AppRegistry::getMonoLogger()?->warning(sprintf('Password change notice of account %d not sent: %s', (int)$account->getUid(), $e->getMessage()));
            return false;
        }
    }
}
