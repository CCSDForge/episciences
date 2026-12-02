<?php

declare(strict_types=1);

namespace unit\library\Episciences\Crossref;

use Episciences\Crossref\DbDoiDepositRepository;
use Episciences_Paper_DoiQueue;
use PHPUnit\Framework\TestCase;
use Zend_Db_Adapter_Abstract;
use Zend_Db_Table_Abstract;

/**
 * doi_queue reads and conditional status updates on the test database.
 * Rows are inserted in a transaction that is rolled back after each test.
 */
final class DbDoiDepositRepositoryTest extends TestCase
{
    private const PAPER_ID = 999999901;

    private ?Zend_Db_Adapter_Abstract $db = null;

    protected function setUp(): void
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        if (!$db instanceof Zend_Db_Adapter_Abstract) {
            self::markTestSkipped('No database adapter available.');
        }
        $this->db = $db;
        $this->db->beginTransaction();
    }

    protected function tearDown(): void
    {
        $this->db?->rollBack();
    }

    private function insertQueue(string $status): void
    {
        $this->db?->insert(T_DOI_QUEUE, [
            'paperid' => self::PAPER_ID,
            'doi_status' => $status,
            'date_init' => '2026-01-01 00:00:00',
            'date_updated' => '2026-01-01 00:00:00',
        ]);
    }

    private function storedStatus(): string|false
    {
        return $this->db?->fetchOne(
            'SELECT doi_status FROM ' . T_DOI_QUEUE . ' WHERE paperid = ?',
            [self::PAPER_ID]
        ) ?? false;
    }

    public function testFindsTheQueueEntryOfThePaper(): void
    {
        $this->insertQueue(Episciences_Paper_DoiQueue::STATUS_ASSIGNED);

        $doiQueue = (new DbDoiDepositRepository($this->db))->findDoiQueue(self::PAPER_ID);

        self::assertNotNull($doiQueue);
        self::assertSame(self::PAPER_ID, $doiQueue->getPaperid());
        self::assertSame(Episciences_Paper_DoiQueue::STATUS_ASSIGNED, $doiQueue->getDoi_status());
    }

    public function testReturnsNullWithoutQueueEntry(): void
    {
        self::assertNull((new DbDoiDepositRepository($this->db))->findDoiQueue(self::PAPER_ID));
    }

    public function testMovesTheStatusWhenItIsStillTheOneRead(): void
    {
        $this->insertQueue(Episciences_Paper_DoiQueue::STATUS_ASSIGNED);

        $moved = (new DbDoiDepositRepository($this->db))->transitionStatus(
            self::PAPER_ID,
            Episciences_Paper_DoiQueue::STATUS_ASSIGNED,
            Episciences_Paper_DoiQueue::STATUS_REQUESTED
        );

        self::assertTrue($moved);
        self::assertSame(Episciences_Paper_DoiQueue::STATUS_REQUESTED, $this->storedStatus());
    }

    public function testNeverOverwritesAStatusChangedInTheMeantime(): void
    {
        // Read as "public" by one process, already moved to "update-pending" by another.
        $this->insertQueue(Episciences_Paper_DoiQueue::STATUS_UPDATE_PENDING);

        $moved = (new DbDoiDepositRepository($this->db))->transitionStatus(
            self::PAPER_ID,
            Episciences_Paper_DoiQueue::STATUS_ASSIGNED,
            Episciences_Paper_DoiQueue::STATUS_REQUESTED
        );

        self::assertFalse($moved);
        self::assertSame(Episciences_Paper_DoiQueue::STATUS_UPDATE_PENDING, $this->storedStatus());
    }

    public function testKeepingTheSameStatusSucceeds(): void
    {
        $this->insertQueue(Episciences_Paper_DoiQueue::STATUS_UPDATE_PENDING);

        self::assertTrue((new DbDoiDepositRepository($this->db))->transitionStatus(
            self::PAPER_ID,
            Episciences_Paper_DoiQueue::STATUS_UPDATE_PENDING,
            Episciences_Paper_DoiQueue::STATUS_UPDATE_PENDING
        ));
    }

    public function testTheDepositLockExcludesAnotherSession(): void
    {
        self::assertNotNull($this->db);
        $adapterClass = $this->db::class;
        /** @var Zend_Db_Adapter_Abstract $other second database session */
        $other = new $adapterClass($this->db->getConfig());
        $mine = new DbDoiDepositRepository($this->db);
        $theirs = new DbDoiDepositRepository($other);

        try {
            self::assertTrue($mine->acquireDepositLock(self::PAPER_ID));
            self::assertFalse($theirs->acquireDepositLock(self::PAPER_ID), 'a second session must not get the lock');

            $mine->releaseDepositLock(self::PAPER_ID);
            self::assertTrue($theirs->acquireDepositLock(self::PAPER_ID), 'the lock is free once released');
        } finally {
            $theirs->releaseDepositLock(self::PAPER_ID);
            $mine->releaseDepositLock(self::PAPER_ID);
            $other->closeConnection();
        }
    }

    public function testFailsWithoutQueueEntry(): void
    {
        self::assertFalse((new DbDoiDepositRepository($this->db))->transitionStatus(
            self::PAPER_ID,
            Episciences_Paper_DoiQueue::STATUS_ASSIGNED,
            Episciences_Paper_DoiQueue::STATUS_REQUESTED
        ));
    }

    /** @return array{last_error: string|null, last_deposit_hash: string|null} */
    private function storedTracking(): array
    {
        /** @var array{last_error: string|null, last_deposit_hash: string|null} $row */
        $row = $this->db?->fetchRow(
            'SELECT last_error, last_deposit_hash FROM ' . T_DOI_QUEUE . ' WHERE paperid = ?',
            [self::PAPER_ID]
        );

        return $row;
    }

    public function testWritesTheTrackingColumnsWithTheStatus(): void
    {
        $this->insertQueue(Episciences_Paper_DoiQueue::STATUS_REQUESTED);
        $this->db?->update(T_DOI_QUEUE, ['last_deposit_hash' => str_repeat('a', 64)], ['paperid = ?' => self::PAPER_ID]);

        self::assertTrue((new DbDoiDepositRepository($this->db))->transitionStatus(
            self::PAPER_ID,
            Episciences_Paper_DoiQueue::STATUS_REQUESTED,
            Episciences_Paper_DoiQueue::STATUS_FAILED,
            ['last_error' => 'Invalid ISSN', 'last_deposit_hash' => null]
        ));

        self::assertSame(Episciences_Paper_DoiQueue::STATUS_FAILED, $this->storedStatus());
        self::assertSame(['last_error' => 'Invalid ISSN', 'last_deposit_hash' => null], $this->storedTracking());
    }

    public function testATrackingColumnNotGivenIsLeftUnchanged(): void
    {
        $this->insertQueue(Episciences_Paper_DoiQueue::STATUS_UPDATE_FAILED);
        $this->db?->update(T_DOI_QUEUE, ['last_error' => 'Timestamp too old'], ['paperid = ?' => self::PAPER_ID]);
        $hash = str_repeat('b', 64);

        self::assertTrue((new DbDoiDepositRepository($this->db))->transitionStatus(
            self::PAPER_ID,
            Episciences_Paper_DoiQueue::STATUS_UPDATE_FAILED,
            Episciences_Paper_DoiQueue::STATUS_UPDATE_PENDING,
            ['last_deposit_hash' => $hash]
        ));

        self::assertSame(['last_error' => 'Timestamp too old', 'last_deposit_hash' => $hash], $this->storedTracking());
    }
}
