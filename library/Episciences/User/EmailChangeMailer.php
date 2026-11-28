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
 * E-mails of an account e-mail address change. Each one is sent in the language of the account.
 *
 * - change requested by the account owner: a confirmation link to the new address, a notice (with the date and the
 *   IP address of the request) to the current one, then a notice to the former address once the link is opened;
 * - change made by an administrator: a notice to the former address and one to the new address.
 */
class EmailChangeMailer
{
    /** @var Closure(Episciences_User, string, array<string, string>): bool */
    private Closure $send;

    /** @var Closure(): DateTimeImmutable */
    private Closure $clock;

    /**
     * @param string $supportEmail address given in the notices to report a change that was not requested
     *                             (see resolveSupportEmail())
     * @param ?Closure(Episciences_User, string, array<string, string>): bool $send defaults to Episciences_Mail_Send::sendMailFromReview()
     * @param ?Closure(): DateTimeImmutable $clock defaults to the current time
     */
    public function __construct(private readonly string $supportEmail, ?Closure $send = null, ?Closure $clock = null)
    {
        $this->send = $send ?? static fn(Episciences_User $recipient, string $type, array $tags): bool
            => Episciences_Mail_Send::sendMailFromReview($recipient, $type, $tags);
        $this->clock = $clock ?? static fn(): DateTimeImmutable => new DateTimeImmutable();
    }

    /**
     * Support address of the notices: the technical support of the journal when set and valid, the platform one otherwise
     */
    public static function resolveSupportEmail(mixed $journalSupportEmail, string $platformSupportEmail): string
    {
        $journalSupportEmail = is_string($journalSupportEmail) ? trim($journalSupportEmail) : '';

        return filter_var($journalSupportEmail, FILTER_VALIDATE_EMAIL) !== false ? $journalSupportEmail : $platformSupportEmail;
    }

    /**
     * Confirmation link, sent to the new address: the account keeps its current address until the link is opened
     * @param int $validitySeconds lifetime of the link, written in the language of the account
     */
    public function sendConfirmationLink(Episciences_User $account, string $newEmail, string $confirmationUrl, int $validitySeconds): bool
    {
        return $this->sendTo($account, $newEmail, Episciences_Mail_TemplatesManager::TYPE_USER_EMAIL_CHANGE_CONFIRMATION, [
            Episciences_Mail_Tags::TAG_NEW_EMAIL => $newEmail,
            Episciences_Mail_Tags::TAG_TOKEN_VALIDATION_LINK => $confirmationUrl,
            Episciences_Mail_Tags::TAG_LINK_VALIDITY => self::formatDuration($validitySeconds, (string)$account->getLangueid()),
        ]);
    }

    /**
     * Duration in days, hours or minutes (the largest whole unit), in French or English (other languages)
     */
    public static function formatDuration(int $seconds, string $locale): string
    {
        $units = [
            [86400, 'jour', 'jours', 'day', 'days'],
            [3600, 'heure', 'heures', 'hour', 'hours'],
            [60, 'minute', 'minutes', 'minute', 'minutes'],
        ];
        $seconds = max(60, $seconds);
        $french = str_starts_with($locale, 'fr');

        foreach ($units as [$size, $frOne, $frMany, $enOne, $enMany]) {
            if ($seconds % $size === 0 || $size === 60) {
                $count = intdiv($seconds, $size);
                $unit = $french ? ($count > 1 ? $frMany : $frOne) : ($count > 1 ? $enMany : $enOne);
                return $count . ' ' . $unit;
            }
        }

        return '';
    }

    /**
     * Notice to the current address that a change was requested, with the date and the IP address of the request,
     * and a link to cancel it
     */
    public function notifyRequested(Episciences_User $account, string $newEmail, ?string $requestIp, string $cancelUrl): bool
    {
        $now = ($this->clock)();

        return $this->sendTo($account, (string)$account->getEmail(), Episciences_Mail_TemplatesManager::TYPE_USER_EMAIL_CHANGE_REQUESTED, [
            Episciences_Mail_Tags::TAG_NEW_EMAIL => $newEmail,
            Episciences_Mail_Tags::TAG_ACTION_DATE => $now->format('Y-m-d'),
            Episciences_Mail_Tags::TAG_ACTION_TIME => $now->format('H:i T'),
            Episciences_Mail_Tags::TAG_REQUEST_IP => $requestIp ?? '-',
            Episciences_Mail_Tags::TAG_CANCEL_LINK => $cancelUrl,
            Episciences_Mail_Tags::TAG_SUPPORT_EMAIL => $this->supportEmail,
        ]);
    }

    /**
     * Notice to the former address once the owner has confirmed the new one
     */
    public function notifyChanged(Episciences_User $account, string $formerEmail, string $newEmail): bool
    {
        return $this->sendTo($account, $formerEmail, Episciences_Mail_TemplatesManager::TYPE_USER_EMAIL_CHANGED, $this->changeTags($formerEmail, $newEmail));
    }

    /**
     * Notices to the former and to the new address of an address changed by an administrator
     * @return bool false when one of them could not be sent
     */
    public function notifyChangedByAdministrator(Episciences_User $account, string $formerEmail, string $newEmail): bool
    {
        $tags = $this->changeTags($formerEmail, $newEmail);
        $formerSent = $this->sendTo($account, $formerEmail, Episciences_Mail_TemplatesManager::TYPE_USER_EMAIL_CHANGED_BY_ADMINISTRATOR, $tags);
        $newSent = $this->sendTo($account, $newEmail, Episciences_Mail_TemplatesManager::TYPE_USER_EMAIL_CHANGED_NEW_ADDRESS, $tags);

        return $formerSent && $newSent;
    }

    /**
     * @return array<string, string>
     */
    private function changeTags(string $formerEmail, string $newEmail): array
    {
        return [
            Episciences_Mail_Tags::TAG_FORMER_EMAIL => $formerEmail,
            Episciences_Mail_Tags::TAG_NEW_EMAIL => $newEmail,
            Episciences_Mail_Tags::TAG_SUPPORT_EMAIL => $this->supportEmail,
        ];
    }

    /**
     * Sends to the given address on behalf of the account (name, username, language), without changing the account.
     * Account-controlled display values are double-escaped so that Sender::send()'s htmlspecialchars_decode()
     * on the HTML body never turns entity-encoded markup into live HTML.
     *
     * @param array<string, string> $tags
     */
    private function sendTo(Episciences_User $account, string $email, string $type, array $tags): bool
    {
        $recipient = clone $account;
        $recipient->setEmail($email);

        $screenName = $recipient->getScreenName();
        if ($screenName === '') {
            $recipient->setScreenName();
            $screenName = $recipient->getScreenName();
        }
        if ($screenName !== '') {
            $recipient->setScreenName(self::escapeForDecodedHtmlBody($screenName));
        }

        $username = (string)$recipient->getUsername();
        if ($username !== '') {
            $recipient->setUsername(self::escapeForDecodedHtmlBody($username));
        }

        try {
            return ($this->send)($recipient, $type, $tags);
        } catch (Zend_Exception $e) {
            AppRegistry::getMonoLogger()?->warning(sprintf('E-mail change notice %s not sent: %s', $type, $e->getMessage()));
            return false;
        }
    }

    private static function escapeForDecodedHtmlBody(string $value): string
    {
        $escaped = htmlspecialchars($value, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8');

        return htmlspecialchars($escaped, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
