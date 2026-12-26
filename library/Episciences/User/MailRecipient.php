<?php

declare(strict_types=1);

namespace Episciences\User;

use Episciences_User;

/**
 * Copy of an account to send an e-mail to, with a screen name (built from the names when the account has none).
 * The display values stay raw: Episciences_Mail::replaceTags() escapes them for the HTML body
 * (@see \Episciences_Mail_Tags::TEXT_TAGS).
 */
final class MailRecipient
{
    public static function of(Episciences_User $account): Episciences_User
    {
        $recipient = clone $account;

        if ($recipient->getScreenName() === '') {
            $recipient->setScreenName();
        }

        return $recipient;
    }
}
