<?php
declare(strict_types=1);

namespace Episciences\Volume;

use Episciences\AppRegistry;
use Episciences_Volume;
use Episciences_VolumesAndSectionsManager;
use Episciences_VolumesManager;
use Throwable;
use Zend_Db_Adapter_Abstract;
use Zend_Db_Expr;
use Zend_Db_Select;
use Zend_Db_Table_Abstract;

/**
 * Deposit queue of the proceedings volume DOIs (doi_queue_volumes): assigned by the volume form,
 * requested then public through the doi:manage command (--volumes).
 */
final class DoiQueueManager
{
    /**
     * Queue entry of a volume, status "not-assigned" when there is none.
     */
    public static function findByVid(int $vid): DoiQueue
    {
        $db = self::db();
        $row = $db->fetchRow($db->select()->from(T_DOI_QUEUE_VOLUMES)->where('vid = ?', $vid));

        return is_array($row) ? DoiQueue::fromRow($row) : new DoiQueue($vid);
    }

    public static function isDoiLocked(int $vid): bool
    {
        return self::findByVid($vid)->isLocked();
    }

    /**
     * Volumes of a journal whose DOI is in the given status, with their settings and editors
     * (what the Crossref export reads) loaded in bulk.
     *
     * @return list<array{volume: Episciences_Volume, doiq: DoiQueue}>
     */
    public static function findByStatus(int $rvid, string $status): array
    {
        $db = self::db();
        $select = self::queuedVolumesSelect($status)
            ->columns(['DOIQ_ID' => 'DQ.id', 'DOIQ_STATUS' => 'DQ.doi_status', 'DOIQ_DATE_UPDATED' => 'DQ.date_updated'])
            ->columns('*', 'V')
            ->where('V.RVID = ?', $rvid)
            ->order('DQ.vid ASC');

        $volumes = [];
        $queue = [];
        foreach ($db->fetchAll($select) as $row) {
            $vid = (int)$row['VID'];
            $queue[$vid] = new DoiQueue(
                $vid,
                (string)$row['DOIQ_STATUS'],
                (int)$row['DOIQ_ID'],
                isset($row['DOIQ_DATE_UPDATED']) ? (string)$row['DOIQ_DATE_UPDATED'] : null
            );
            unset($row['DOIQ_ID'], $row['DOIQ_STATUS'], $row['DOIQ_DATE_UPDATED']);
            Episciences_VolumesAndSectionsManager::dataProcess($row, 'decode');
            $volumes[$vid] = new Episciences_Volume($row);
        }

        Episciences_VolumesManager::loadSettingsForVolumes($volumes);
        Episciences_VolumesManager::loadEditorsForVolumes($volumes);

        $result = [];
        foreach ($volumes as $vid => $volume) {
            $result[] = ['volume' => $volume, 'doiq' => $queue[$vid]];
        }

        return $result;
    }

    /**
     * Journals owning at least one volume whose DOI is in the given status: the journals for which
     * findByStatus() finds work. Inactive journals are returned too: the caller decides how to report them.
     *
     * @return list<array<string, mixed>> REVIEW rows, ordered by RVID
     */
    public static function findJournalsWithPendingDois(string $status): array
    {
        $select = self::queuedVolumesSelect($status)
            ->distinct()
            ->join(['R' => T_REVIEW], 'R.RVID = V.RVID', ['R.*'])
            ->order('R.RVID ASC');

        return array_values(self::db()->fetchAll($select));
    }

    /**
     * Queue entries in the given status joined to their volume, without any selected column.
     */
    private static function queuedVolumesSelect(string $status): Zend_Db_Select
    {
        return self::db()->select()
            ->from(['DQ' => T_DOI_QUEUE_VOLUMES], [])
            ->join(['V' => T_VOLUMES], 'V.VID = DQ.vid', [])
            ->where('DQ.doi_status = ?', $status);
    }

    /**
     * Queue a volume DOI, or change the status of its entry. A requested or registered DOI keeps
     * its status whatever is queued.
     *
     * @return int affected rows, 0 on error
     */
    public static function add(DoiQueue $doiQueue): int
    {
        $db = self::db();
        $table = $db->quoteIdentifier(T_DOI_QUEUE_VOLUMES);
        // The new_row alias makes an unqualified doi_status ambiguous
        $currentStatus = $table . '.`doi_status`';

        $sql = sprintf(
            'INSERT INTO %1$s (`vid`, `doi_status`, `date_init`, `date_updated`) VALUES (%2$d, %3$s, NOW(), NOW()) AS new_row'
            . ' ON DUPLICATE KEY UPDATE `doi_status` = IF(%4$s IN (%5$s), %4$s, new_row.`doi_status`), `date_updated` = NOW()',
            $table,
            $doiQueue->getVid(),
            $db->quote($doiQueue->getStatus()),
            $currentStatus,
            $db->quote(DoiQueue::LOCKED_STATUSES)
        );

        try {
            return $db->query($sql)->rowCount();
        } catch (Throwable $e) {
            self::logError('adding', $doiQueue->getVid(), $e);
            return 0;
        }
    }

    /**
     * @return bool false on database error
     */
    public static function update(DoiQueue $doiQueue): bool
    {
        try {
            self::db()->update(
                T_DOI_QUEUE_VOLUMES,
                [
                    // Raw value: update() binds it
                    'doi_status' => $doiQueue->getStatus(),
                    'date_updated' => new Zend_Db_Expr('NOW()'),
                ],
                ['vid = ?' => $doiQueue->getVid()]
            );
            return true;
        } catch (Throwable $e) {
            self::logError('updating', $doiQueue->getVid(), $e);
            return false;
        }
    }

    /**
     * Move an assigned DOI to requested before it is deposited: from then on the volume form
     * keeps the DOI as it is. Call it under ProceedingsDoiLock.
     *
     * @return bool false when the DOI is no longer assigned or on database error
     */
    public static function claim(int $vid): bool
    {
        try {
            return self::db()->update(
                T_DOI_QUEUE_VOLUMES,
                ['doi_status' => DoiQueue::STATUS_REQUESTED, 'date_updated' => new Zend_Db_Expr('NOW()')],
                ['vid = ?' => $vid, 'doi_status = ?' => DoiQueue::STATUS_ASSIGNED]
            ) === 1;
        } catch (Throwable $e) {
            self::logError('claiming', $vid, $e);
            return false;
        }
    }

    /**
     * Forget a DOI rejected by Crossref that the managers removed (DOI removed, volume no longer a proceedings).
     * A locked DOI (assigned, requested, public) is never removed.
     *
     * @return int affected rows, 0 on error
     */
    public static function removeFailed(int $vid): int
    {
        try {
            return self::db()->delete(T_DOI_QUEUE_VOLUMES, [
                'vid = ?' => $vid,
                'doi_status = ?' => DoiQueue::STATUS_FAILED,
            ]);
        } catch (Throwable $e) {
            self::logError('removing', $vid, $e);
            return 0;
        }
    }

    private static function db(): Zend_Db_Adapter_Abstract
    {
        return Zend_Db_Table_Abstract::getDefaultAdapter();
    }

    private static function logError(string $action, int $vid, Throwable $e): void
    {
        AppRegistry::getMonoLogger()?->error(sprintf('Error %s the DOI queue entry of volume #%d: %s', $action, $vid, $e->getMessage()));
    }
}
