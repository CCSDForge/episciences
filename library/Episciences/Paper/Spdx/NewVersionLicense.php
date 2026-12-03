<?php

namespace Episciences\Paper\Spdx;

use Episciences\AppRegistry;
use Episciences_Paper;
use Episciences_Paper_Licence;
use Episciences_Paper_LicenceManager;
use Throwable;
use Zend_Db_Expr;
use Zend_Db_Table_Abstract;

/**
 * License of a new version of a paper (new DOCID).
 *
 * The license is stored per DOCID (raw license and SPDX code). A new version gets the license of the
 * repository, like a first version, even if the journal chose the license of the previous version:
 * the new deposit prevails. Without a repository license, the new version has none, and the journal can set it.
 * The license of the repositories without license API comes later, from the enrichment (EnrichmentLicense).
 *
 * A tmp version is not a new deposit (no repository): it keeps the license of the version it comes from.
 */
final class NewVersionLicense
{
    /**
     * Never throws: the new version is already saved, a failure is logged
     */
    public function import(Episciences_Paper $paper): void
    {
        $docId = (int)$paper->getDocid();

        try {
            if ($paper->isTmp()) {
                $this->copyFromPreviousVersion($paper->getPaperid(), $docId);
                return;
            }

            $this->fetchFromRepository($paper);
        } catch (Throwable $e) {
            AppRegistry::getMonoLogger()?->warning(sprintf(
                'License of the new version docid %d failed: %s: %s',
                $docId,
                $e::class,
                $e->getMessage()
            ));
        }
    }

    private function fetchFromRepository(Episciences_Paper $paper): void
    {
        $repoId = $paper->getRepoid();

        // The license of the repositories without license API comes from the enrichment
        if (!Episciences_Paper_LicenceManager::hasLicenceApi($repoId)) {
            return;
        }

        $response = Episciences_Paper_LicenceManager::getApiResponseByRepoId($repoId, $paper->getIdentifier(), $paper->getVersion());
        Episciences_Paper_LicenceManager::insertLicenceFromApiByRepoIdOrFail((string)$repoId, $response, (int)$paper->getDocid(), $paper->getIdentifier());
    }

    /**
     * Raw license and SPDX code copied together, like they were stored for the previous version
     */
    private function copyFromPreviousVersion(int $paperId, int $docId): void
    {
        $previousDocId = $this->findPreviousDocId($paperId, $docId);

        if ($previousDocId === null) {
            return;
        }

        Episciences_Paper_LicenceManager::writeTogether(static function () use ($previousDocId, $docId): void {
            // Read in the transaction of the writes: the raw license and the SPDX code come from one snapshot
            $previous = Episciences_Paper_LicenceManager::getLicenceObjectByDocId($previousDocId);
            $previousCode = LicenseCodeManager::getCode($previousDocId);
            $previousCode = is_string($previousCode) && $previousCode !== '' ? $previousCode : null;

            if ($previous !== null) {
                Episciences_Paper_LicenceManager::insertOrFail([self::copyOf($previous, $docId)]);
            }

            if ($previousCode !== null) {
                (new LicenseCode(['code' => $previousCode, 'docid' => $docId]))->save();
            }
        });
    }

    /**
     * @return array<string, mixed>
     */
    private static function copyOf(Episciences_Paper_Licence $previous, int $docId): array
    {
        $copy = ['licence' => $previous->getLicence() ?? '', 'docid' => $docId];

        if ($previous->getSourceId() !== null) {
            $copy['sourceId'] = $previous->getSourceId();
        }

        // Keeps the journal choice protected from the next repository updates
        if ($previous->getUid() !== null) {
            $copy['uid'] = $previous->getUid();
        }

        return $copy;
    }

    private function findPreviousDocId(int $paperId, int $docId): ?int
    {
        if ($paperId <= 0 || $docId <= 0) {
            return null;
        }

        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $select = $db?->select()
            ->from(T_PAPERS, [new Zend_Db_Expr('MAX(DOCID)')])
            ->where('PAPERID = ?', $paperId)
            ->where('DOCID < ?', $docId);

        $previousDocId = $select ? (int)$db->fetchOne($select) : 0;

        return $previousDocId > 0 ? $previousDocId : null;
    }
}
