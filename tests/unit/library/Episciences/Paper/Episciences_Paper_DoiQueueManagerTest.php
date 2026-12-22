<?php

declare(strict_types=1);

namespace unit\library\Episciences\Paper;

use Episciences_Paper;
use Episciences_Paper_DoiQueue;
use Episciences_Paper_DoiQueueManager;
use PHPUnit\Framework\TestCase;
use Zend_Db_Adapter_Abstract;
use Zend_Db_Table_Abstract;

/**
 * Journal selection of `doi:manage --all` and update of a queue entry. Rows are inserted in a transaction
 * that is rolled back after each test.
 *
 * @covers Episciences_Paper_DoiQueueManager
 */
final class Episciences_Paper_DoiQueueManagerTest extends TestCase
{
    private const JOURNAL_ASSIGNED = 999501;
    private const JOURNAL_REQUESTED = 999502;
    private const JOURNAL_PUBLIC = 999503;
    private const JOURNAL_UNPUBLISHED = 999504;
    private const JOURNAL_NO_DOI = 999505;

    private const TEST_JOURNALS = [
        self::JOURNAL_ASSIGNED,
        self::JOURNAL_REQUESTED,
        self::JOURNAL_PUBLIC,
        self::JOURNAL_UNPUBLISHED,
        self::JOURNAL_NO_DOI,
    ];

    private ?Zend_Db_Adapter_Abstract $db = null;
    private int $nextPaperId = 999501;

    protected function setUp(): void
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        if (!$db instanceof Zend_Db_Adapter_Abstract) {
            self::markTestSkipped('No database adapter available.');
        }
        $this->db = $db;
        $this->db->beginTransaction();

        foreach (self::TEST_JOURNALS as $rvid) {
            $this->db->insert(T_REVIEW, [
                'RVID' => $rvid,
                'CODE' => 'doiqueue-test-' . $rvid,
                'NAME' => 'DOI queue test journal',
                'STATUS' => 1,
                'CREATION' => '2026-01-01 00:00:00',
                'PIWIKID' => 0,
            ]);
        }

        $this->insertPendingDoi(self::JOURNAL_ASSIGNED, Episciences_Paper_DoiQueue::STATUS_ASSIGNED);
        $this->insertPendingDoi(self::JOURNAL_ASSIGNED, Episciences_Paper_DoiQueue::STATUS_ASSIGNED);
        $this->insertPendingDoi(self::JOURNAL_REQUESTED, Episciences_Paper_DoiQueue::STATUS_REQUESTED);
        $this->insertPendingDoi(self::JOURNAL_PUBLIC, Episciences_Paper_DoiQueue::STATUS_PUBLIC);
        $this->insertPendingDoi(self::JOURNAL_UNPUBLISHED, Episciences_Paper_DoiQueue::STATUS_ASSIGNED, Episciences_Paper::STATUS_ACCEPTED);
        $this->insertPendingDoi(self::JOURNAL_NO_DOI, Episciences_Paper_DoiQueue::STATUS_ASSIGNED, Episciences_Paper::STATUS_PUBLISHED, '');
    }

    protected function tearDown(): void
    {
        $this->db?->rollBack();
    }

    private function insertPendingDoi(
        int $rvid,
        string $doiStatus,
        int $paperStatus = Episciences_Paper::STATUS_PUBLISHED,
        string $doi = '10.1234/test'
    ): void {
        $paperId = $this->nextPaperId++;

        $this->db->insert(T_PAPERS, [
            'PAPERID' => $paperId,
            'DOI' => $doi,
            'RVID' => $rvid,
            'UID' => 1,
            'STATUS' => $paperStatus,
            'IDENTIFIER' => 'test-' . $paperId,
            'REPOID' => 0,
            'RECORD' => '',
            'WHEN' => '2026-01-01 00:00:00',
            'SUBMISSION_DATE' => '2026-01-01 00:00:00',
        ]);

        $this->db->insert(T_DOI_QUEUE, [
            'paperid' => $paperId,
            'doi_status' => $doiStatus,
            'date_init' => '2026-01-01 00:00:00',
        ]);
    }

    /**
     * @param list<string> $doiStatuses
     * @return list<int> RVIDs of the test journals found, in the returned order
     */
    private function findTestJournals(array $doiStatuses): array
    {
        $rvids = array_map(
            static fn(array $row): int => (int)$row['RVID'],
            Episciences_Paper_DoiQueueManager::findJournalsWithPendingDois($doiStatuses)
        );

        return array_values(array_intersect($rvids, self::TEST_JOURNALS));
    }

    public function testAssignedStatusReturnsOnlyJournalsWithAssignedDoisOnPublishedPapers(): void
    {
        self::assertSame([self::JOURNAL_ASSIGNED], $this->findTestJournals([Episciences_Paper_DoiQueue::STATUS_ASSIGNED]));
    }

    public function testCheckStatusesReturnOnlyJournalsWithRequestedDois(): void
    {
        self::assertSame(
            [self::JOURNAL_REQUESTED],
            $this->findTestJournals([Episciences_Paper_DoiQueue::STATUS_REQUESTED, Episciences_Paper_DoiQueue::STATUS_UPDATE_PENDING])
        );
    }

    public function testRowsAreFullJournalRows(): void
    {
        $rows = array_values(array_filter(
            Episciences_Paper_DoiQueueManager::findJournalsWithPendingDois([Episciences_Paper_DoiQueue::STATUS_ASSIGNED]),
            static fn(array $row): bool => (int)$row['RVID'] === self::JOURNAL_ASSIGNED
        ));

        self::assertCount(1, $rows);
        self::assertSame('doiqueue-test-' . self::JOURNAL_ASSIGNED, $rows[0]['CODE']);
        self::assertSame(1, (int)$rows[0]['STATUS']);
    }

    public function testNoStatusReturnsNoJournal(): void
    {
        self::assertSame([], Episciences_Paper_DoiQueueManager::findJournalsWithPendingDois([]));
    }

    /**
     * A caller that builds the queue entry from scratch (manual DOI save) changes the status
     * only: the Crossref diagnostic and the hash of the last deposit are kept.
     */
    public function testUpdateLeavesTheTrackingColumnsUnchanged(): void
    {
        $paperId = $this->nextPaperId++;
        $this->db->insert(T_DOI_QUEUE, [
            'paperid' => $paperId,
            'doi_status' => Episciences_Paper_DoiQueue::STATUS_FAILED,
            'last_error' => 'Invalid ISSN',
            'last_deposit_hash' => str_repeat('a', 64),
            'date_init' => '2026-01-01 00:00:00',
            'date_updated' => '2026-01-01 00:00:00',
        ]);
        $queueId = (int) $this->db->lastInsertId();

        $doiQueue = new Episciences_Paper_DoiQueue([
            'paperid' => $paperId,
            'doi_status' => Episciences_Paper_DoiQueue::STATUS_ASSIGNED,
        ]);
        $doiQueue->setId_doi_queue($queueId);

        self::assertSame(1, Episciences_Paper_DoiQueueManager::update($doiQueue));
        self::assertSame(
            ['doi_status' => 'assigned', 'last_error' => 'Invalid ISSN', 'last_deposit_hash' => str_repeat('a', 64)],
            $this->db->fetchRow(
                'SELECT doi_status, last_error, last_deposit_hash FROM ' . T_DOI_QUEUE . ' WHERE id_doi_queue = ?',
                [$queueId]
            )
        );
    }
}
