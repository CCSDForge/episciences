<?php

declare(strict_types=1);

namespace Episciences\Crossref;

use Episciences\AppRegistry;
use Episciences_Paper;
use Episciences_Paper_DoiQueue;
use Episciences_Paper_Logger;
use Episciences_PapersManager;
use Zend_Db_Adapter_Abstract;
use Zend_Db_Expr;
use Zend_Db_Table_Abstract;
use Zend_Exception;

/**
 * DoiDepositRepository on the main database. The doi_queue table is read and written
 * here directly (conditional status update); the published version of the paper is
 * still loaded through Episciences_PapersManager, which builds the full Episciences_Paper.
 */
final class DbDoiDepositRepository implements DoiDepositRepository
{
    public function __construct(private readonly ?Zend_Db_Adapter_Abstract $db = null)
    {
    }

    public function findDoiQueue(int $paperId): ?Episciences_Paper_DoiQueue
    {
        $row = $this->db()->fetchRow(
            $this->db()->select()->from(T_DOI_QUEUE)->where('paperid = ?', $paperId)
        );

        return is_array($row) ? new Episciences_Paper_DoiQueue($row) : null;
    }

    public function findPublishedVersion(int $paperId): ?Episciences_Paper
    {
        $docId = Episciences_PapersManager::getPublishedPaperId($paperId);
        if ($docId === 0) {
            return null;
        }

        $paper = Episciences_PapersManager::get($docId, false);

        return $paper instanceof Episciences_Paper ? $paper : null;
    }

    private const array TRACKING_COLUMNS = ['last_error' => true, 'last_deposit_hash' => true];

    public function transitionStatus(int $paperId, string $fromStatus, string $toStatus, array $tracking = []): bool
    {
        $values = array_intersect_key($tracking, self::TRACKING_COLUMNS)
            + ['doi_status' => $toStatus, 'date_updated' => new Zend_Db_Expr('NOW()')];

        try {
            $updated = $this->db()->update(
                T_DOI_QUEUE,
                $values,
                ['paperid = ?' => $paperId, 'doi_status = ?' => $fromStatus]
            );
        } catch (Zend_Exception $e) {
            AppRegistry::getMonoLogger()?->error(sprintf(
                'Paper #%d: DOI status "%s" -> "%s" not saved: %s',
                $paperId,
                $fromStatus,
                $toStatus,
                $e->getMessage()
            ));
            return false;
        }

        if ($updated === 1) {
            return true;
        }

        // 0 rows: either another process changed the status (refused), or $fromStatus === $toStatus
        // and MySQL saw nothing to change within the same second: read the status again to tell.
        return $this->findDoiQueue($paperId)?->getDoi_status() === $toStatus && $fromStatus === $toStatus;
    }

    public function logDeposit(Episciences_Paper $publishedVersion, array $detail): void
    {
        $publishedVersion->log(Episciences_Paper_Logger::CODE_DOI_CROSSREF_DEPOSIT, null, $detail);
    }

    private function db(): Zend_Db_Adapter_Abstract
    {
        return $this->db ?? Zend_Db_Table_Abstract::getDefaultAdapter();
    }
}
