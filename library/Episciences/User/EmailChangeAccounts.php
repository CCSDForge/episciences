<?php

declare(strict_types=1);

namespace Episciences\User;

use Episciences_User;
use Zend_Db_Exception;

/**
 * Accounts read and saved by an e-mail address change (see EmailChangeService)
 */
class EmailChangeAccounts
{
    /**
     * The account with its current data, null when it does not exist (anymore)
     * @throws Zend_Db_Exception
     */
    public function load(int $uid): ?Episciences_User
    {
        // a fresh read: the request-level cache may hold the address being replaced
        Episciences_User::forgetStaticCache($uid);
        $account = new Episciences_User();

        $account->findWithCAS($uid);

        // findWithCAS() returns null for an unknown account (despite its PHPDoc): check what was loaded instead.
        // The UID alone is not enough, the local data may exist without the CAS account
        return (int)$account->getUid() === $uid && (string)$account->getEmail() !== '' ? $account : null;
    }

    public function save(Episciences_User $account): bool
    {
        return (bool)$account->save();
    }

    /**
     * Whether another account already uses this address
     */
    public function isTakenByAnotherAccount(string $email, int $uid): bool
    {
        return EmailPolicy::findConflictingUid($email, $uid) !== null;
    }
}
