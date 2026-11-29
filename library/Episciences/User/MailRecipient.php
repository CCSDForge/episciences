<?php

declare(strict_types=1);

namespace Episciences\User;

use Episciences_User;

/**
 * Copy of an account to send an e-mail to. Sender::send() runs htmlspecialchars_decode() on the HTML body, so the
 * account-controlled display values (screen name, username) are double-escaped: entity-encoded markup stored in them
 * never turns into live HTML in the e-mail.
 */
final class MailRecipient
{
    public static function of(Episciences_User $account): Episciences_User
    {
        $recipient = clone $account;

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

        return $recipient;
    }

    private static function escapeForDecodedHtmlBody(string $value): string
    {
        $escaped = htmlspecialchars($value, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8');

        return htmlspecialchars($escaped, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
