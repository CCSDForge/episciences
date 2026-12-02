<?php

declare(strict_types=1);

namespace unit\library\Episciences\Volume;

use Episciences_Volume;
use Episciences\Volume\DoiQueue;
use Episciences\Volume\DoiQueueManager;
use PHPUnit\Framework\TestCase;
use unit\modules\support\RecordingDbAdapter;
use Zend_Db_Adapter_Abstract;
use Zend_Db_Table_Abstract;

/**
 * DOI queue of the proceedings volumes (doi_queue_volumes).
 *
 * @covers \Episciences\Volume\DoiQueueManager
 */
final class DoiQueueManagerTest extends TestCase
{
    private const RVID = 42;

    private ?RecordingDbAdapter $db = null;

    private ?Zend_Db_Adapter_Abstract $previousAdapter = null;

    protected function setUp(): void
    {
        $this->previousAdapter = Zend_Db_Table_Abstract::getDefaultAdapter();
        $this->db = new RecordingDbAdapter();
        Zend_Db_Table_Abstract::setDefaultAdapter($this->db);
    }

    protected function tearDown(): void
    {
        Zend_Db_Table_Abstract::setDefaultAdapter($this->previousAdapter);
    }

    public function testUpdateStoresTheRawStatus(): void
    {
        $doiQueue = new DoiQueue(1134, DoiQueue::STATUS_REQUESTED);

        self::assertTrue(DoiQueueManager::update($doiQueue));

        $updates = $this->db->updates();
        self::assertCount(1, $updates);
        self::assertSame(T_DOI_QUEUE_VOLUMES, $updates[0]['table']);
        self::assertSame('requested', $updates[0]['values']['doi_status'], 'The ENUM refuses a quoted value');
        self::assertSame(['vid = ?' => 1134], $updates[0]['where'], 'vid is unique in the queue');
        self::assertArrayNotHasKey('vid', $updates[0]['values']);
    }

    public function testFindByStatusFiltersByJournalAndStatus(): void
    {
        $this->db
            ->respondTo('/FROM `doi_queue_volumes`/', [
                ['DOIQ_ID' => '3', 'DOIQ_STATUS' => 'assigned', 'VID' => '1134', 'RVID' => (string)self::RVID, 'POSITION' => '1', 'titles' => '{"en":"Proceedings"}'],
            ])
            ->respondTo('/FROM `VOLUME_SETTING`/', [
                ['VID' => '1134', 'SETTING' => Episciences_Volume::VOLUME_IS_PROCEEDING, 'VALUE' => '1'],
            ]);

        $result = DoiQueueManager::findByStatus(self::RVID, DoiQueue::STATUS_ASSIGNED);

        $queueQuery = $this->db->selects()[0];
        self::assertStringContainsString('INNER JOIN `VOLUME` AS `V` ON V.VID = DQ.vid', $queueQuery);
        self::assertStringContainsString('(V.RVID = 42)', $queueQuery);
        self::assertStringContainsString("(DQ.doi_status = 'assigned')", $queueQuery);
        self::assertStringContainsString('(VID IN (1134))', $this->db->selects()[1], 'Settings are loaded in bulk');

        self::assertCount(1, $result);
        self::assertInstanceOf(Episciences_Volume::class, $result[0]['volume']);
        self::assertSame(1134, (int)$result[0]['volume']->getVid());
        self::assertSame(['en' => 'Proceedings'], $result[0]['volume']->getTitles());
        self::assertSame(1, $result[0]['volume']->isProceeding());
        self::assertSame(3, $result[0]['doiq']->getId());
        self::assertSame(1134, $result[0]['doiq']->getVid());
        self::assertSame(DoiQueue::STATUS_ASSIGNED, $result[0]['doiq']->getStatus());
    }

    public function testFindByStatusLoadsNothingMoreWithoutQueuedVolume(): void
    {
        self::assertSame([], DoiQueueManager::findByStatus(self::RVID, DoiQueue::STATUS_REQUESTED));
        self::assertCount(1, $this->db->selects(), 'No settings nor editors query for an empty queue');
    }

    public function testFindJournalsWithPendingDoisSelectsEachJournalOnceByStatus(): void
    {
        $this->db->respondTo('/FROM `doi_queue_volumes`/', [['RVID' => '42', 'CODE' => 'jtest', 'STATUS' => '1']]);

        $journals = DoiQueueManager::findJournalsWithPendingDois(DoiQueue::STATUS_REQUESTED);

        $query = $this->db->selects()[0];
        self::assertStringStartsWith('SELECT DISTINCT `R`.*', $query);
        self::assertStringContainsString('INNER JOIN `VOLUME` AS `V` ON V.VID = DQ.vid', $query);
        self::assertStringContainsString('INNER JOIN `REVIEW` AS `R` ON R.RVID = V.RVID', $query);
        self::assertStringContainsString("(DQ.doi_status = 'requested')", $query);
        self::assertSame([['RVID' => '42', 'CODE' => 'jtest', 'STATUS' => '1']], $journals);
    }

    /**
     * The same query on MySQL (ONLY_FULL_GROUP_BY), inside a transaction rolled back.
     */
    public function testFindJournalsWithPendingDoisOnTheDatabase(): void
    {
        $db = $this->previousAdapter;
        if (!$db instanceof Zend_Db_Adapter_Abstract) {
            self::markTestSkipped('No database adapter available.');
        }
        Zend_Db_Table_Abstract::setDefaultAdapter($db);
        $rvid = (int)$db->fetchOne('SELECT RVID FROM ' . T_REVIEW . ' WHERE RVID > 0 ORDER BY RVID LIMIT 1');
        if ($rvid === 0) {
            self::markTestSkipped('No journal in the test database.');
        }

        $db->beginTransaction();
        try {
            foreach ([999999901, 999999902] as $position => $vid) {
                $db->insert(T_VOLUMES, ['VID' => $vid, 'RVID' => $rvid, 'POSITION' => $position]);
                $db->insert(T_DOI_QUEUE_VOLUMES, ['vid' => $vid, 'doi_status' => DoiQueue::STATUS_REQUESTED, 'date_init' => '2026-01-01 00:00:00']);
            }

            $rvids = array_map(
                static fn(array $row): int => (int)$row['RVID'],
                DoiQueueManager::findJournalsWithPendingDois(DoiQueue::STATUS_REQUESTED)
            );

            self::assertCount(1, array_keys($rvids, $rvid, true), 'A journal with two queued volumes is listed once');
        } finally {
            $db->rollBack();
        }
    }

    public function testAddNeverChangesARequestedOrRegisteredStatus(): void
    {
        DoiQueueManager::add(new DoiQueue(1134, DoiQueue::STATUS_ASSIGNED));

        $sql = $this->db->queries()[0]['sql'];
        self::assertStringStartsWith('INSERT INTO `doi_queue_volumes`', $sql);
        self::assertStringContainsString("VALUES (1134, 'assigned', NOW(), NOW()) AS new_row", $sql);
        self::assertStringContainsString(
            "IF(`doi_queue_volumes`.`doi_status` IN ('assigned', 'requested', 'public'), `doi_queue_volumes`.`doi_status`, new_row.`doi_status`)",
            $sql
        );
    }

    /**
     * @dataProvider lockedStatusProvider
     */
    public function testFindByVidAndLockedStatus(?string $status, bool $locked): void
    {
        if ($status !== null) {
            $this->db->respondTo('/FROM `doi_queue_volumes` WHERE \(vid = 1134\)/', [['id' => '1', 'vid' => '1134', 'doi_status' => $status]]);
        }

        self::assertSame($status ?? DoiQueue::STATUS_NOT_ASSIGNED, DoiQueueManager::findByVid(1134)->getStatus());
        self::assertSame($locked, DoiQueueManager::isDoiLocked(1134));
    }

    /**
     * @return array<string, array{string|null, bool}>
     */
    public static function lockedStatusProvider(): array
    {
        return [
            'no entry' => [null, false],
            'assigned' => [DoiQueue::STATUS_ASSIGNED, true],
            'failed' => [DoiQueue::STATUS_FAILED, false],
            'requested' => [DoiQueue::STATUS_REQUESTED, true],
            'public' => [DoiQueue::STATUS_PUBLIC, true],
        ];
    }

    public function testRemoveFailedOnlyDeletesAFailedEntry(): void
    {
        DoiQueueManager::removeFailed(1134);

        self::assertSame(
            [['table' => T_DOI_QUEUE_VOLUMES, 'where' => ['vid = ?' => 1134, 'doi_status = ?' => DoiQueue::STATUS_FAILED]]],
            $this->db->deletes()
        );
    }

    public function testRemoveFailedReturnsZeroOnDatabaseError(): void
    {
        $failingDb = $this->createMock(Zend_Db_Adapter_Abstract::class);
        $failingDb->method('delete')->willThrowException(new \Zend_Db_Statement_Exception('Lock wait timeout exceeded'));
        Zend_Db_Table_Abstract::setDefaultAdapter($failingDb);

        self::assertSame(0, DoiQueueManager::removeFailed(1134));
    }

    public function testClaimOnlyMovesAnAssignedDoiToRequested(): void
    {
        self::assertTrue(DoiQueueManager::claim(1134));

        $updates = $this->db->updates();
        self::assertSame(DoiQueue::STATUS_REQUESTED, $updates[0]['values']['doi_status']);
        self::assertSame(['vid = ?' => 1134, 'doi_status = ?' => DoiQueue::STATUS_ASSIGNED], $updates[0]['where']);
    }

    public function testClaimFailsWhenTheDoiIsNoLongerAssigned(): void
    {
        $this->db->setAffectedRows(0);

        self::assertFalse(DoiQueueManager::claim(1134));
    }
}
