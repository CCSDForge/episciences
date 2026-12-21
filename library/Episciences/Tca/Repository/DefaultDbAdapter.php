<?php

declare(strict_types=1);

namespace Episciences\Tca\Repository;

use RuntimeException;
use Zend_Db_Adapter_Abstract;
use Zend_Db_Table_Abstract;

/**
 * The application database, for the TCA classes built without an explicit adapter.
 */
final class DefaultDbAdapter
{
    private function __construct()
    {
    }

    /** @throws RuntimeException the application has no default database adapter (not bootstrapped) */
    public static function adapter(): Zend_Db_Adapter_Abstract
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();

        if (!$db instanceof Zend_Db_Adapter_Abstract) {
            throw new RuntimeException('No default database adapter');
        }

        return $db;
    }
}
