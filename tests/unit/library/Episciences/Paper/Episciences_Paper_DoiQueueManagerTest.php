<?php

namespace unit\library\Episciences\Paper;

use Episciences_Paper_DoiQueue;
use Episciences_Paper_DoiQueueManager;
use PHPUnit\Framework\TestCase;
use Zend_Db_Adapter_Abstract;
use Zend_Db_Table_Abstract;

/**
 * @covers Episciences_Paper_DoiQueueManager
 */
final class Episciences_Paper_DoiQueueManagerTest extends TestCase
{
    private const PAPER_ID = 999999904;

    /**
     * A caller that builds the queue entry from scratch (manual DOI save) changes the status
     * only: the Crossref diagnostic and the hash of the last deposit are kept.
     */
    public function testUpdateLeavesTheTrackingColumnsUnchanged(): void
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        if (!$db instanceof Zend_Db_Adapter_Abstract) {
            self::markTestSkipped('No database adapter available.');
        }

        $db->beginTransaction();
        try {
            $db->insert(T_DOI_QUEUE, [
                'paperid' => self::PAPER_ID,
                'doi_status' => Episciences_Paper_DoiQueue::STATUS_FAILED,
                'last_error' => 'Invalid ISSN',
                'last_deposit_hash' => str_repeat('a', 64),
                'date_init' => '2026-01-01 00:00:00',
                'date_updated' => '2026-01-01 00:00:00',
            ]);
            $queueId = (int) $db->lastInsertId();

            $doiQueue = new Episciences_Paper_DoiQueue([
                'paperid' => self::PAPER_ID,
                'doi_status' => Episciences_Paper_DoiQueue::STATUS_ASSIGNED,
            ]);
            $doiQueue->setId_doi_queue($queueId);

            self::assertSame(1, Episciences_Paper_DoiQueueManager::update($doiQueue));
            self::assertSame(
                ['doi_status' => 'assigned', 'last_error' => 'Invalid ISSN', 'last_deposit_hash' => str_repeat('a', 64)],
                $db->fetchRow(
                    'SELECT doi_status, last_error, last_deposit_hash FROM ' . T_DOI_QUEUE . ' WHERE id_doi_queue = ?',
                    [$queueId]
                )
            );
        } finally {
            $db->rollBack();
        }
    }
}
