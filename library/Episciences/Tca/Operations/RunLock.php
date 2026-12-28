<?php

declare(strict_types=1);

namespace Episciences\Tca\Operations;

use RuntimeException;
use Zend_Db_Adapter_Abstract;
use Zend_Db_Table_Abstract;

/**
 * A named lock held for one run of a cron command, so that a run never overlaps the previous one: a MySQL lock
 * (GET_LOCK, not waiting), shared by every host using the database, and released by MySQL when the process dies.
 *
 * GET_LOCK names are global to the MySQL server: the name of the database is part of the lock name, so that two
 * environments on the same server do not block each other.
 */
final readonly class RunLock
{
    public function __construct(private ?Zend_Db_Adapter_Abstract $db = null)
    {
    }

    /** True when the lock is taken; false when another run holds it. */
    public function acquire(string $name): bool
    {
        return (int)$this->db()->fetchOne('SELECT GET_LOCK(?, 0)', [$this->scoped($name)]) === 1;
    }

    public function release(string $name): void
    {
        $this->db()->fetchOne('SELECT RELEASE_LOCK(?)', [$this->scoped($name)]);
    }

    /** At most 64 characters (MySQL): the name, then the MD5 of the database name (32 characters). */
    public function scoped(string $name): string
    {
        $config = $this->db()->getConfig();
        $database = is_string($config['dbname'] ?? null) ? $config['dbname'] : '';

        return substr($name, 0, 31) . '_' . md5($database);
    }

    private function db(): Zend_Db_Adapter_Abstract
    {
        return $this->db ?? Zend_Db_Table_Abstract::getDefaultAdapter() ?? throw new RuntimeException('No database adapter.');
    }
}
