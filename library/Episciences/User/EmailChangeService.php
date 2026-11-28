<?php

declare(strict_types=1);

namespace Episciences\User;

use Closure;
use Episciences\User\Token\AccountTokenRepository;
use Episciences\User\Token\TokenPurpose;
use Episciences_User;
use Zend_Db_Exception;

/**
 * E-mail address change of an account.
 *
 * Requested by the account owner, the new address must be confirmed: a single-use link is sent to it (the token keeps
 * the new address, see TokenPurpose::EMAIL_CHANGE), the current address is notified, and the account changes only
 * when the link is opened. Made by an administrator, the change is immediate and both addresses are notified.
 */
class EmailChangeService
{
    /** A new link is not sent within this delay after the previous one */
    public const RESEND_DELAY_SECONDS = 60;

    /** @var Closure(string): string */
    private Closure $confirmationUrl;

    /**
     * @param Closure(string): string $confirmationUrl absolute URL of the confirmation page for a link token
     */
    public function __construct(
        private readonly AccountTokenRepository $tokens,
        private readonly EmailChangeMailer $mailer,
        private readonly EmailChangeAccounts $accounts,
        Closure $confirmationUrl
    ) {
        $this->confirmationUrl = $confirmationUrl;
    }

    /**
     * Sends a confirmation link to the new address and notifies the current one; the account is not changed
     * @throws Zend_Db_Exception when the token cannot be saved
     */
    public function request(Episciences_User $account, string $newEmail, ?string $requestIp): EmailChangeStatus
    {
        $uid = (int)$account->getUid();

        if ($this->tokens->issuedWithin($uid, TokenPurpose::EMAIL_CHANGE, self::RESEND_DELAY_SECONDS)) {
            return EmailChangeStatus::TOO_SOON;
        }

        $token = $this->tokens->issue($uid, $newEmail, TokenPurpose::EMAIL_CHANGE);

        $validity = TokenPurpose::EMAIL_CHANGE->ttlSeconds();

        if (!$this->mailer->sendConfirmationLink($account, $newEmail, ($this->confirmationUrl)($token), $validity)) {
            // a link nobody received must not stay usable, and must not delay a new request
            $this->tokens->revokeAll($uid, TokenPurpose::EMAIL_CHANGE);
            return EmailChangeStatus::FAILED;
        }

        if (!$this->mailer->notifyRequested($account, $newEmail, $requestIp)) {
            trigger_error(sprintf('E-mail change of account %d: the current address could not be notified', $uid), E_USER_WARNING);
        }

        return EmailChangeStatus::LINK_SENT;
    }

    /**
     * Whether a confirmation link can still be used, without using it
     */
    public function isValidLink(mixed $token): bool
    {
        return $this->pendingAddress($token) !== null;
    }

    /**
     * New address of a confirmation link that can still be used, null otherwise (the link is not used)
     */
    public function pendingAddress(mixed $token): ?string
    {
        return $this->tokens->find($token, TokenPurpose::EMAIL_CHANGE)?->email;
    }

    /**
     * Applies the new address of a confirmation link, which can be used only once
     * @param mixed $token the token taken from the request
     * @throws Zend_Db_Exception
     */
    public function confirm(mixed $token): EmailChangeConfirmation
    {
        $accountToken = $this->tokens->consume($token, TokenPurpose::EMAIL_CHANGE);
        $account = $accountToken === null ? null : $this->accounts->load($accountToken->uid);

        if ($accountToken === null || $account === null) {
            return new EmailChangeConfirmation(EmailChangeStatus::INVALID_LINK);
        }

        $uid = $accountToken->uid;
        $newEmail = $accountToken->email;
        $formerEmail = (string)$account->getEmail();

        if (EmailPolicy::isSameAddress($newEmail, $formerEmail)) {
            return new EmailChangeConfirmation(EmailChangeStatus::CHANGED, $uid);
        }

        $status = $this->apply($account, $newEmail);

        if ($status !== EmailChangeStatus::CHANGED) {
            // the link can be used again once the problem is solved
            $this->tokens->restore((string)$token, $accountToken);
            return new EmailChangeConfirmation($status, $uid);
        }

        $this->revokeAccountLinks($uid);

        if (!$this->mailer->notifyChanged($account, $formerEmail, $newEmail)) {
            trigger_error(sprintf('E-mail change of account %d: the former address could not be notified', $uid), E_USER_WARNING);
        }

        return new EmailChangeConfirmation(EmailChangeStatus::CHANGED, $uid);
    }

    /**
     * Notifies the former and the new address of an address changed (and saved) by an administrator
     */
    public function notifyChangedByAdministrator(Episciences_User $account, string $formerEmail, string $newEmail): void
    {
        if (!$this->mailer->notifyChangedByAdministrator($account, $formerEmail, $newEmail)) {
            trigger_error(sprintf('E-mail change of account %d: a notice could not be sent', (int)$account->getUid()), E_USER_WARNING);
        }
    }

    private function apply(Episciences_User $account, string $newEmail): EmailChangeStatus
    {
        if ($this->accounts->isTakenByAnotherAccount($newEmail, (int)$account->getUid())) {
            return EmailChangeStatus::ADDRESS_TAKEN;
        }

        $account->setEmail($newEmail);

        return $this->accounts->save($account) ? EmailChangeStatus::CHANGED : EmailChangeStatus::FAILED;
    }

    /**
     * Links sent before the change (to the former address, or for another new address) must not work anymore.
     * A failure is only logged: the change is done, the links then expire on their own.
     */
    private function revokeAccountLinks(int $uid): void
    {
        try {
            $this->tokens->revokeAll($uid, ...TokenPurpose::cases());
        } catch (Zend_Db_Exception $e) {
            trigger_error(sprintf('Account links of account %d could not be revoked: %s', $uid, $e->getMessage()), E_USER_WARNING);
        }
    }
}
