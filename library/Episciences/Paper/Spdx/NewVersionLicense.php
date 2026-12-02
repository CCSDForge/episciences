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
 * The license is stored per DOCID (raw license and SPDX code). A license chosen by the journal on the
 * previous version applies to the new one: the author accepted the license of the journal when submitting.
 * Otherwise, the new version gets the license returned by the repository, like a first version, or else
 * the license of the previous version. The license of the repositories without license API comes later,
 * from the enrichment (EnrichmentLicense).
 */
final class NewVersionLicense
{
    /**
     * Never throws: the new version is already saved, a failure is logged
     */
    public function import(Episciences_Paper $paper): void
    {
        $docId = (int)$paper->getDocid();
        $previous = null;
        $previousCode = null;

        try {
            [$previous, $previousCode] = $this->previousLicense($paper->getPaperid(), $docId);
        } catch (Throwable $e) {
            $this->logFailure('read the previous version', $docId, $e);
        }

        if (!Episciences_Paper_LicenceManager::isJournalChoice($previous, $previousCode)) {
            try {
                $this->fetchFromRepository($paper);
            } catch (Throwable $e) {
                $this->logFailure('fetch from the repository', $docId, $e);
            }
        }

        try {
            $this->carryOver($docId, $previous, $previousCode);
        } catch (Throwable $e) {
            $this->logFailure('copy from the previous version', $docId, $e);
        }
    }

    /**
     * What to copy from the previous version to the new one
     *
     * @param Episciences_Paper_Licence|null $previous raw license of the previous version
     * @param string|null $previousCode SPDX code of the previous version
     * @param string|null $fetchedLicence license returned by the repository for the new version
     * @return array{licence: bool, code: bool}
     */
    public static function plan(?Episciences_Paper_Licence $previous, ?string $previousCode, ?string $fetchedLicence): array
    {
        // The journal choice applies to every version; otherwise the repository license prevails
        $copy = Episciences_Paper_LicenceManager::isJournalChoice($previous, $previousCode) || ($fetchedLicence ?? '') === '';

        return [
            'licence' => $copy && ($previous?->getLicence() ?? '') !== '',
            'code' => $copy && $previousCode !== null,
        ];
    }

    private function fetchFromRepository(Episciences_Paper $paper): void
    {
        $repoId = $paper->getRepoid();

        // A tmp version has no repository; the license of the other repositories comes from the enrichment
        if ($repoId <= 0 || !Episciences_Paper_LicenceManager::hasLicenceApi($repoId)) {
            return;
        }

        $response = Episciences_Paper_LicenceManager::getApiResponseByRepoId($repoId, $paper->getIdentifier(), $paper->getVersion());
        Episciences_Paper_LicenceManager::insertLicenceFromApiByRepoIdOrFail((string)$repoId, $response, (int)$paper->getDocid(), $paper->getIdentifier());
    }

    private function carryOver(int $docId, ?Episciences_Paper_Licence $previous, ?string $previousCode): void
    {
        if ($previous === null && $previousCode === null) {
            return;
        }

        $fetched = Episciences_Paper_LicenceManager::getLicenceObjectByDocId($docId);
        $plan = self::plan($previous, $previousCode, $fetched?->getLicence());

        // Raw license and SPDX code copied together, like they were stored for the previous version
        Episciences_Paper_LicenceManager::writeTogether(static function () use ($plan, $previous, $previousCode, $docId): void {
            if ($plan['licence'] && $previous !== null) {
                Episciences_Paper_LicenceManager::insertOrFail([self::copyOf($previous, $docId)]);
            }

            if ($plan['code'] && $previousCode !== null) {
                (new LicenseCode(['code' => $previousCode, 'docid' => $docId]))->save();
            }
        });
    }

    /**
     * Raw license and SPDX code of the previous version; [null, null] without previous version
     *
     * @return array{0: Episciences_Paper_Licence|null, 1: string|null}
     */
    private function previousLicense(int $paperId, int $docId): array
    {
        $previousDocId = $this->findPreviousDocId($paperId, $docId);

        if ($previousDocId === null) {
            return [null, null];
        }

        return [Episciences_Paper_LicenceManager::getLicenceObjectByDocId($previousDocId), self::code($previousDocId)];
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

    private static function code(int $docId): ?string
    {
        $code = LicenseCodeManager::getCode($docId);

        return is_string($code) && $code !== '' ? $code : null;
    }

    private function logFailure(string $step, int $docId, Throwable $e): void
    {
        AppRegistry::getMonoLogger()?->warning(sprintf(
            'License of the new version docid %d (%s) failed: %s: %s',
            $docId,
            $step,
            $e::class,
            $e->getMessage()
        ));
    }
}
