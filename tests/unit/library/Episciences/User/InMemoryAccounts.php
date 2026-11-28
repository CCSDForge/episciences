<?php

declare(strict_types=1);

namespace unit\library\Episciences\User;

use Closure;
use Episciences\User\EmailChangeAccounts;
use Episciences_User;
use Zend_Db_Exception;

/**
 * Accounts kept in memory: UID => e-mail address
 */
final class InMemoryAccounts extends EmailChangeAccounts
{
    /** @var array<int, string> */
    private array $emails = [];
    public bool $saveFails = false;
    public ?Zend_Db_Exception $loadThrows = null;
    public ?Zend_Db_Exception $saveThrows = null;
    /** @var ?Closure(Episciences_User): void */
    public ?Closure $onBeforeSave = null;
    /** @var ?Closure(int): void */
    public ?Closure $onLoad = null;

    public function add(int $uid, string $email): void
    {
        $this->emails[$uid] = $email;
    }

    public function remove(int $uid): void
    {
        unset($this->emails[$uid]);
    }

    public function emailOf(int $uid): ?string
    {
        return $this->emails[$uid] ?? null;
    }

    public function load(int $uid): ?Episciences_User
    {
        if ($this->onLoad !== null) {
            ($this->onLoad)($uid);
        }
        if ($this->loadThrows !== null) {
            throw $this->loadThrows;
        }

        return isset($this->emails[$uid]) ? new Episciences_User(['UID' => $uid, 'EMAIL' => $this->emails[$uid]]) : null;
    }

    public function save(Episciences_User $account): bool
    {
        if ($this->onBeforeSave !== null) {
            ($this->onBeforeSave)($account);
        }
        if ($this->saveThrows !== null) {
            throw $this->saveThrows;
        }
        if ($this->saveFails) {
            return false;
        }
        $this->emails[(int)$account->getUid()] = (string)$account->getEmail();
        return true;
    }

    public function isTakenByAnotherAccount(string $email, int $uid): bool
    {
        foreach ($this->emails as $otherUid => $otherEmail) {
            if ($otherUid !== $uid && strcasecmp($otherEmail, $email) === 0) {
                return true;
            }
        }
        return false;
    }
}
