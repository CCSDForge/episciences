<?php

declare(strict_types=1);

namespace unit\library\Episciences\Paper;

use Episciences\Paper\Spdx\LicenseSpdxResolver;
use Episciences_Paper_LicenceManager;
use PDO;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Zend_Db_Adapter_Abstract;
use Zend_Db_Exception;
use Zend_Db_Statement_Interface;
use Zend_Db_Table_Abstract;

/**
 * The raw license and its SPDX code are written together: both are kept, or none.
 *
 * @coversDefaultClass Episciences_Paper_LicenceManager
 */
final class LicenceWriteTogetherTest extends TestCase
{
    private const array LICENCE = ['licence' => 'https://creativecommons.org/licenses/by/4.0', 'docid' => 12, 'sourceId' => 1];

    private ?Zend_Db_Adapter_Abstract $previousAdapter = null;

    /** @var list<string> transaction calls, in order */
    private array $calls = [];

    protected function setUp(): void
    {
        $this->previousAdapter = Zend_Db_Table_Abstract::getDefaultAdapter();
    }

    protected function tearDown(): void
    {
        Zend_Db_Table_Abstract::setDefaultAdapter($this->previousAdapter);
    }

    /**
     * @covers ::writeTogether
     */
    public function testCommitsTheWrites(): void
    {
        $this->useAdapter(false);

        $result = Episciences_Paper_LicenceManager::writeTogether(function (): int {
            $this->calls[] = 'writes';
            return 2;
        });

        self::assertSame(2, $result);
        self::assertSame(['beginTransaction', 'writes', 'commit'], $this->calls);
    }

    /**
     * @covers ::writeTogether
     */
    public function testRollsBackWhenAWriteFails(): void
    {
        $this->useAdapter(false);

        try {
            Episciences_Paper_LicenceManager::writeTogether(function (): void {
                $this->calls[] = 'writes';
                throw new RuntimeException('SPDX code not saved');
            });
        } catch (RuntimeException $e) {
            $this->calls[] = 'thrown: ' . $e->getMessage();
        }

        // The error of the writes is thrown again, after the rollback
        self::assertSame(['beginTransaction', 'writes', 'rollBack', 'thrown: SPDX code not saved'], $this->calls);
    }

    /**
     * @covers ::writeTogether
     */
    public function testJoinsATransactionAlreadyStarted(): void
    {
        $this->useAdapter(true);

        Episciences_Paper_LicenceManager::writeTogether(function (): void {
            $this->calls[] = 'writes';
        });

        self::assertSame(['writes'], $this->calls);
    }

    /**
     * @covers ::storeWithCode
     */
    public function testStoresTheLicenseAndItsCodeInOneTransaction(): void
    {
        $this->useAdapter(false);

        $stored = Episciences_Paper_LicenceManager::storeWithCode(self::LICENCE, 'CC-BY-4.0');

        self::assertSame(1, $stored);
        self::assertSame(['beginTransaction', 'query: licence', 'prepare: code', 'commit'], $this->calls);
    }

    /**
     * @covers ::storeWithCode
     */
    public function testDeletesTheCodeOfAPreviousLicenseWithoutSpdxEquivalent(): void
    {
        $this->useAdapter(false);

        Episciences_Paper_LicenceManager::storeWithCode(self::LICENCE, LicenseSpdxResolver::NO_ASSERTION);

        self::assertSame(['beginTransaction', 'query: licence', 'delete: code', 'commit'], $this->calls);
    }

    /**
     * @covers ::storeWithCode
     */
    public function testLeavesTheCodeAsIsWhenItsResolutionFailed(): void
    {
        $this->useAdapter(false);

        Episciences_Paper_LicenceManager::storeWithCode(self::LICENCE, null);

        self::assertSame(['beginTransaction', 'query: licence', 'commit'], $this->calls);
    }

    /**
     * @covers ::storeWithCode
     */
    public function testNoCodeWithoutTheLicense(): void
    {
        $this->useAdapter(false, true);

        try {
            Episciences_Paper_LicenceManager::storeWithCode(self::LICENCE, 'CC-BY-4.0');
            self::fail('The failure of the license write must be thrown');
        } catch (Zend_Db_Exception $e) {
            $this->calls[] = 'thrown';
        }

        self::assertSame(['beginTransaction', 'query: licence', 'rollBack', 'thrown'], $this->calls);
    }

    private function useAdapter(bool $inTransaction, bool $licenceWriteFails = false): void
    {
        $connection = $this->createMock(PDO::class);
        $connection->method('inTransaction')->willReturn($inTransaction);

        /** @var Zend_Db_Adapter_Abstract&MockObject $db */
        $db = $this->getMockBuilder(Zend_Db_Adapter_Abstract::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getConnection', 'beginTransaction', 'commit', 'rollBack', 'query', 'prepare', 'delete', 'lastInsertId'])
            ->getMockForAbstractClass();
        $db->method('getConnection')->willReturn($connection);

        foreach (['beginTransaction', 'commit', 'rollBack'] as $method) {
            $db->method($method)->willReturnCallback(function () use ($method, $db): Zend_Db_Adapter_Abstract {
                $this->calls[] = $method;
                return $db;
            });
        }

        $statement = $this->createMock(Zend_Db_Statement_Interface::class);
        $statement->method('rowCount')->willReturn(1);
        $statement->method('execute')->willReturn(true);

        $db->method('query')->willReturnCallback(function () use ($statement, $licenceWriteFails): Zend_Db_Statement_Interface {
            $this->calls[] = 'query: licence';

            if ($licenceWriteFails) {
                throw new Zend_Db_Exception('license not stored');
            }

            return $statement;
        });
        $db->method('prepare')->willReturnCallback(function () use ($statement): Zend_Db_Statement_Interface {
            $this->calls[] = 'prepare: code';
            return $statement;
        });
        $db->method('delete')->willReturnCallback(function (): int {
            $this->calls[] = 'delete: code';
            return 1;
        });

        Zend_Db_Table_Abstract::setDefaultAdapter($db);
    }
}
