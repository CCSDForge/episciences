<?php

declare(strict_types=1);

namespace unit\library\Episciences\Submit\Checklist;

use Zend_Db_Adapter_Pdo_Sqlite;

/**
 * In-memory SQLite copy of the REVIEW_SETTING table, for the submission checklist tests
 */
final class ChecklistTestDatabase
{
    public static function create(): Zend_Db_Adapter_Pdo_Sqlite
    {
        $db = new Zend_Db_Adapter_Pdo_Sqlite(['dbname' => ':memory:']);
        $db->query(sprintf(
            'CREATE TABLE %s (RVID INTEGER NOT NULL, SETTING TEXT NOT NULL, VALUE TEXT, PRIMARY KEY (RVID, SETTING))',
            T_REVIEW_SETTINGS
        ));

        return $db;
    }
}
