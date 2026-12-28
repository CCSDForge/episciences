<?php

declare(strict_types=1);

namespace integration\library\Episciences\Tca;

use Episciences\Tca\Operations\RunLock;
use PHPUnit\Framework\TestCase;
use Zend_Db_Adapter_Pdo_Mysql;
use Zend_Db_Table_Abstract;

/**
 * RunLock on MySQL: a second session (another run of the cron command, on any host) cannot take the lock until the
 * first one releases it. Skipped without a MySQL database.
 *
 * @covers \Episciences\Tca\Operations\RunLock
 */
final class MysqlRunLockTest extends TestCase
{
    private const string NAME = 'tca_lock_test';

    public function testASecondSessionCannotTakeTheLockUntilItIsReleased(): void
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();

        if (!$db instanceof Zend_Db_Adapter_Pdo_Mysql) {
            self::markTestSkipped('No MySQL database adapter available.');
        }

        $first = new RunLock($db);
        $other = new Zend_Db_Adapter_Pdo_Mysql($db->getConfig());
        $second = new RunLock($other);

        try {
            self::assertTrue($first->acquire(self::NAME));
            self::assertFalse($second->acquire(self::NAME), 'held by the first session');

            $first->release(self::NAME);

            self::assertTrue($second->acquire(self::NAME), 'released');
        } finally {
            $first->release(self::NAME);
            $second->release(self::NAME);
            $other->closeConnection();
        }
    }

    public function testTheLockNameNamesTheDatabaseAndFitsMysql(): void
    {
        $lock = new RunLock(new Zend_Db_Adapter_Pdo_Mysql(['dbname' => 'episciences', 'username' => '', 'password' => '', 'host' => '']));
        $other = new RunLock(new Zend_Db_Adapter_Pdo_Mysql(['dbname' => 'episciences_preprod', 'username' => '', 'password' => '', 'host' => '']));

        self::assertSame('tca_check_pending_' . md5('episciences'), $lock->scoped('tca_check_pending'));
        self::assertNotSame($lock->scoped('tca_check_pending'), $other->scoped('tca_check_pending'));
        self::assertLessThanOrEqual(64, strlen($lock->scoped(str_repeat('x', 80))));
    }
}
