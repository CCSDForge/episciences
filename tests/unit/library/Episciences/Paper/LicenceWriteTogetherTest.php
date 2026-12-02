<?php

declare(strict_types=1);

namespace unit\library\Episciences\Paper;

use Episciences_Paper_LicenceManager;
use PDO;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Zend_Db_Adapter_Abstract;
use Zend_Db_Table_Abstract;

/**
 * The raw license and its SPDX code are written together: both are kept, or none.
 *
 * @coversDefaultClass Episciences_Paper_LicenceManager
 */
final class LicenceWriteTogetherTest extends TestCase
{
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

    private function useAdapter(bool $inTransaction): void
    {
        $connection = $this->createMock(PDO::class);
        $connection->method('inTransaction')->willReturn($inTransaction);

        /** @var Zend_Db_Adapter_Abstract&MockObject $db */
        $db = $this->getMockBuilder(Zend_Db_Adapter_Abstract::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getConnection', 'beginTransaction', 'commit', 'rollBack'])
            ->getMockForAbstractClass();
        $db->method('getConnection')->willReturn($connection);

        foreach (['beginTransaction', 'commit', 'rollBack'] as $method) {
            $db->method($method)->willReturnCallback(function () use ($method, $db): Zend_Db_Adapter_Abstract {
                $this->calls[] = $method;
                return $db;
            });
        }

        Zend_Db_Table_Abstract::setDefaultAdapter($db);
    }
}
