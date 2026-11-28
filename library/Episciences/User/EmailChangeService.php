<?php

declare(strict_types=1);

namespace Episciences\User;

use Closure;
use Episciences\AppRegistry;
use Episciences\User\Token\AccountToken;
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

    /** Page of a confirmation link */
    public const CONFIRM_ACTION = 'confirmemailchange';

    /** Page of a cancellation link */
    public const CANCEL_ACTION = 'cancelemailchange';

    /** @var Closure(string, string): string */
    private Closure $linkUrl;

    /**
     * @param Closure(string, string): string $linkUrl absolute URL of a link page (CONFIRM_ACTION or CANCEL_ACTION)
     *                                                 for a link token
     */
    public function __construct(
        private readonly AccountTokenRepository $tokens,
        private readonly EmailChangeMailer $mailer,
        private readonly EmailChangeAccounts $accounts,
        Closure $linkUrl
    ) {
        $this->linkUrl = $linkUrl;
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

        try {
            // the current address can cancel the change, e.g. when the request was not made by the account owner
            $cancelToken = $this->tokens->issue($uid, (string)$account->getEmail(), TokenPurpose::EMAIL_CHANGE_CANCEL);
        } catch (Zend_Db_Exception $e) {
            // a change that cannot be cancelled must not be confirmed, nor delay a new request
            $this->tokens->revoke($token);
            throw $e;
        }

        $validity = TokenPurpose::EMAIL_CHANGE->ttlSeconds();

        if (!$this->mailer->sendConfirmationLink($account, $newEmail, ($this->linkUrl)(self::CONFIRM_ACTION, $token), $validity)) {
            // a link nobody received must not stay usable, and must not delay a new request; only the links of this
            // request are revoked, a later request may have sent its own in the meantime
            $this->tokens->revoke($token, $cancelToken);
            return EmailChangeStatus::FAILED;
        }

        if (!$this->mailer->notifyRequested($account, $newEmail, $requestIp, ($this->linkUrl)(self::CANCEL_ACTION, $cancelToken))) {
            self::warn(sprintf('E-mail change of account %d: the current address could not be notified', $uid));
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
     * Whether a cancellation link can still be used, without using it
     */
    public function isValidCancelLink(mixed $token): bool
    {
        return $this->tokens->find($token, TokenPurpose::EMAIL_CHANGE_CANCEL) !== null;
    }

    /**
     * Cancels the pending change of a cancellation link, which can be used only once: the confirmation link sent to
     * the new address no longer works.
     *
     * The cancellation link is the token that a confirmation claims before applying the new address (see confirm()):
     * whichever of the two requests deletes it first wins, so a cancellation never reports CANCELLED for a change
     * that is applied.
     * @param mixed $token the token taken from the request
     */
    public function cancel(mixed $token): EmailChangeStatus
    {
        $cancelToken = $this->tokens->consume($token, TokenPurpose::EMAIL_CHANGE_CANCEL);

        if ($cancelToken === null) {
            return EmailChangeStatus::INVALID_LINK;
        }

        try {
            $this->tokens->revokeAll($cancelToken->uid, TokenPurpose::EMAIL_CHANGE);
        } catch (Zend_Db_Exception $e) {
            self::warn(sprintf('E-mail change of account %d: the change could not be cancelled: %s', $cancelToken->uid, $e->getMessage()));
            $this->restoreLink((string)$token, $cancelToken);
            return EmailChangeStatus::FAILED;
        }

        return EmailChangeStatus::CANCELLED;
    }

    /**
     * Applies the new address of a confirmation link, which can be used only once
     * @param mixed $token the token taken from the request
     */
    public function confirm(mixed $token): EmailChangeConfirmation
    {
        $accountToken = $this->tokens->consume($token, TokenPurpose::EMAIL_CHANGE);

        if ($accountToken === null) {
            return new EmailChangeConfirmation(EmailChangeStatus::INVALID_LINK);
        }

        $uid = $accountToken->uid;

        try {
            $account = $this->accounts->load($uid);
        } catch (Zend_Db_Exception $e) {
            self::warn(sprintf('E-mail change of account %d: account could not be loaded: %s', $uid, $e->getMessage()));
            $this->restoreLink((string)$token, $accountToken);
            return new EmailChangeConfirmation(EmailChangeStatus::FAILED, $uid);
        }

        if ($account === null) {
            return new EmailChangeConfirmation(EmailChangeStatus::INVALID_LINK);
        }

        if (EmailPolicy::isSameAddress($accountToken->email, (string)$account->getEmail())) {
            $this->revokeAccountLinks($uid);
            return new EmailChangeConfirmation(EmailChangeStatus::CHANGED, $uid);
        }

        return new EmailChangeConfirmation($this->applyUncancelled($account, (string)$token, $accountToken), $uid);
    }

    /**
     * Applies the new address unless the change has been cancelled: the cancellation link is claimed first, and put
     * back with the confirmation link when the address cannot be applied.
     */
    private function applyUncancelled(Episciences_User $account, string $token, AccountToken $accountToken): EmailChangeStatus
    {
        $uid = $accountToken->uid;
        $newEmail = $accountToken->email;
        $formerEmail = (string)$account->getEmail();

        try {
            $cancelLinks = $this->tokens->claimAll($uid, TokenPurpose::EMAIL_CHANGE_CANCEL);
        } catch (Zend_Db_Exception $e) {
            self::warn(sprintf('E-mail change of account %d: the cancellation link could not be revoked: %s', $uid, $e->getMessage()));
            $this->restoreLink($token, $accountToken);
            return EmailChangeStatus::FAILED;
        }

        if ($cancelLinks === []) {
            // cancelled in the meantime, from the current address: the confirmation link stays revoked
            return EmailChangeStatus::INVALID_LINK;
        }

        try {
            $status = $this->apply($account, $newEmail);
        } catch (Zend_Db_Exception $e) {
            self::warn(sprintf('E-mail change of account %d: account could not be saved: %s', $uid, $e->getMessage()));
            $status = EmailChangeStatus::FAILED;
        }

        if ($status !== EmailChangeStatus::CHANGED) {
            // both links can be used again once the problem is solved
            $this->restoreLink($token, $accountToken, $cancelLinks);
            return $status;
        }

        $this->revokeAccountLinks($uid);

        if (!$this->mailer->notifyChanged($account, $formerEmail, $newEmail)) {
            self::warn(sprintf('E-mail change of account %d: the former address could not be notified', $uid));
        }

        return EmailChangeStatus::CHANGED;
    }

    /**
     * Puts back a consumed link (and claimed cancellation links) after a failure. A failure is only logged: the link
     * then stops working, and a new change can be requested.
     * @param list<array<string, mixed>> $cancelLinks
     */
    private function restoreLink(string $token, AccountToken $accountToken, array $cancelLinks = []): void
    {
        try {
            $this->tokens->restore($token, $accountToken);
            $this->tokens->putBack($cancelLinks);
        } catch (Zend_Db_Exception $e) {
            self::warn(sprintf('E-mail change of account %d: a link could not be restored: %s', $accountToken->uid, $e->getMessage()));
        }
    }

    /**
     * Notifies the former and the new address of an address changed (and saved) by an administrator
     */
    public function notifyChangedByAdministrator(Episciences_User $account, string $formerEmail, string $newEmail): void
    {
        if (!$this->mailer->notifyChangedByAdministrator($account, $formerEmail, $newEmail)) {
            self::warn(sprintf('E-mail change of account %d: a notice could not be sent', (int)$account->getUid()));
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
            self::warn(sprintf('Account links of account %d could not be revoked: %s', $uid, $e->getMessage()));
        }
    }

    private static function warn(string $message): void
    {
        AppRegistry::getMonoLogger()?->warning($message);
    }
}
