<?php

declare(strict_types=1);

namespace Episciences\Tca\Repository;

use PDOException;
use Throwable;
use Zend_Db_Exception;

/**
 * Recognizes an integrity constraint violation in a database error (SQLSTATE 23000, in MySQL as in SQLite).
 *
 * 23000 also covers NOT NULL and foreign key violations: callers confirm that the duplicate really exists before
 * treating the error as one.
 */
final class DuplicateKey
{
    private const string INTEGRITY_SQLSTATE = '23000';

    private function __construct()
    {
    }

    public static function isViolation(Zend_Db_Exception $e): bool
    {
        for ($current = $e; $current instanceof Throwable; $current = $current->getPrevious()) {
            if ($current instanceof PDOException && (string)$current->getCode() === self::INTEGRITY_SQLSTATE) {
                return true;
            }
        }

        return false;
    }
}
