<?php

use Episciences\AppRegistry;

class Episciences_Paper_DoiQueueManager
{
    /**
     * @param int $paperId
     * @return Episciences_Paper_DoiQueue
     */
    public static function findByPaperId(int $paperId)
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $query = $db->select()
            ->from(T_DOI_QUEUE)
            ->where('paperid = ?', $paperId);

        $res = $db->fetchRow($query);
        if (empty($res)) {
            $doiQueue = null;
        } else {
            $doiQueue = $res;
        }
        return new Episciences_Paper_DoiQueue($doiQueue);
    }

    /**
     * @param Episciences_Paper_DoiQueue $doiQueue
     * @return int
     */
    public static function add(Episciences_Paper_DoiQueue $doiQueue): int
    {

        $db = Zend_Db_Table_Abstract::getDefaultAdapter();

        $nowDb = new Zend_DB_Expr('NOW()');
        $values = [
            'paperid' => $doiQueue->getPaperid(),
            'doi_status' => $doiQueue->getDoi_status(),
            'date_init' => $nowDb,
            'date_updated' => $nowDb
        ];
        try {
            if ($db->insert(T_DOI_QUEUE, $values)) {
                $resInsert = $db->lastInsertId();
            } else {
                $resInsert = 0;
            }
        } catch (Zend_Db_Adapter_Exception $exception) {
            error_log($exception->getMessage());
            error_log('Error adding DOI request queue for  for paperId ' . $doiQueue->getPaperid() . ' status ' . $doiQueue->getDoi_status());
            $resInsert = 0;
        }
        return $resInsert;
    }

    /**
     * Saves the paper ID and the DOI status. The tracking columns (last_error, last_deposit_hash)
     * are left unchanged: they are written with a status transition only
     * (Episciences\Crossref\DoiDepositRepository::transitionStatus()), so a caller that builds
     * the queue entry from scratch never erases them.
     *
     * @param Episciences_Paper_DoiQueue $doiQueue
     * @return int
     */
    public static function update(Episciences_Paper_DoiQueue $doiQueue): int
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $where['id_doi_queue = ?'] = $doiQueue->getId_doi_queue();

        $values = [
            'paperid' => $doiQueue->getPaperid(),
            'doi_status' => $doiQueue->getDoi_status(),
            'date_updated' => new Zend_DB_Expr('NOW()')
        ];
        try {
            $resUpdate = $db->update(T_DOI_QUEUE, $values, $where);
        } catch (Zend_Db_Adapter_Exception|Zend_Db_Statement_Exception $exception) {
            // Statement errors (e.g. a status missing from the doi_status ENUM) must not
            // stop a batch after a deposit was already sent to Crossref.
            AppRegistry::getMonoLogger()?->error(sprintf(
                'doi_queue #%d: status "%s" not saved: %s',
                $doiQueue->getId_doi_queue(),
                $doiQueue->getDoi_status(),
                $exception->getMessage()
            ));
            $resUpdate = 0;
        }
        return $resUpdate;
    }

    /**
     * @param int $paperId
     * @return bool
     */
    public static function delete(int $paperId): bool
    {
        if ($paperId < 1) {
            return false;
        }
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $resDelete = $db->delete(T_DOI_QUEUE, ['paperid = ?' => $paperId]);
        return $resDelete > 0;
    }


    /**
     * @param int $rvid
     * @param $paperStatus
     * @param $doiQueueStatus
     * @return array
     * @throws Zend_Db_Statement_Exception
     */
    public static function findDoisByStatus($rvid, $paperStatus, $doiQueueStatus): array
    {

        $result = [];
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $query = $db->query("SELECT * FROM ". T_DOI_QUEUE . " DQ, `PAPERS` P WHERE P.RVID = ? AND P.DOI !='' AND P.PAPERID = DQ.paperid AND P.STATUS = ?  AND DQ.doi_status = ? ORDER BY P.PAPERID",
            [$rvid, $paperStatus, $doiQueueStatus]);

        foreach ($query->fetchAll() as $k => $row) {
            $p = new Episciences_Paper($row);
            $q = new Episciences_Paper_DoiQueue($row);
            $result[$k]['paper'] = $p;
            $result[$k]['doiq'] = $q;
        }
        return $result;
    }

    /**
     * Papers of a journal with the given paper status whose doi_queue status is one of $doiQueueStatuses.
     *
     * @param list<string> $doiQueueStatuses
     * @return array<int, array{paper: Episciences_Paper, doiq: Episciences_Paper_DoiQueue}>
     */
    public static function findDoisByStatuses(int $rvid, int $paperStatus, array $doiQueueStatuses): array
    {
        if ($doiQueueStatuses === []) {
            return [];
        }

        $select = self::queuedDoisSelect($paperStatus, $doiQueueStatuses)
            ->columns('*', 'DQ')
            ->columns('*', 'P')
            ->where('P.RVID = ?', $rvid)
            ->order('P.PAPERID ASC');

        $result = [];
        foreach ($select->getAdapter()->fetchAll($select) as $row) {
            $result[] = [
                'paper' => new Episciences_Paper($row),
                'doiq' => new Episciences_Paper_DoiQueue($row),
            ];
        }

        return $result;
    }

    /**
     * Journals owning at least one published paper whose doi_queue status is one of $doiQueueStatuses:
     * the journals for which findDoisByStatuses() with the published paper status finds work.
     * Inactive journals are returned too: the caller decides how to report them.
     *
     * @param list<string> $doiQueueStatuses
     * @return list<array<string, mixed>> REVIEW rows, ordered by RVID
     * @throws Zend_Db_Select_Exception
     */
    public static function findJournalsWithPendingDois(array $doiQueueStatuses): array
    {
        if ($doiQueueStatuses === []) {
            return [];
        }

        $select = self::queuedDoisSelect(Episciences_Paper::STATUS_PUBLISHED, $doiQueueStatuses)
            ->distinct()
            ->join(['R' => T_REVIEW], 'R.RVID = P.RVID', ['R.*'])
            ->order('R.RVID ASC');

        return array_values($select->getAdapter()->fetchAll($select));
    }

    /**
     * doi_queue entries with a DOI, of papers with the given status, without any selected column.
     *
     * @param list<string> $doiQueueStatuses
     */
    private static function queuedDoisSelect(int $paperStatus, array $doiQueueStatuses): Zend_Db_Select
    {
        return Zend_Db_Table_Abstract::getDefaultAdapter()->select()
            ->from(['DQ' => T_DOI_QUEUE], [])
            ->join(['P' => T_PAPERS], 'P.PAPERID = DQ.paperid', [])
            ->where("P.DOI != ''")
            ->where('P.STATUS = ?', $paperStatus)
            ->where('DQ.doi_status IN (?)', $doiQueueStatuses);
    }
}
