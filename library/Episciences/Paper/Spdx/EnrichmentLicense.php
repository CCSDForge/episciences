<?php

namespace Episciences\Paper\Spdx;

use Episciences_Paper;
use Episciences_Paper_Licence;
use Episciences_Paper_LicenceManager;
use Episciences_Tools;
use Zend_Db_Exception;

/**
 * License found in the enrichment of a record (Episciences_Repositories_Common::LICENSE_ENRICHMENT).
 *
 * Only used for the repositories whose license is not fetched by Episciences_Paper_LicenceManager:
 * for the other ones, the license fetched from the repository prevails.
 * Stored like a license fetched from a repository: raw license and SPDX code; never replaces
 * a license chosen by the journal (Episciences_Paper_LicenceManager::isJournalChoice()).
 * Several licenses, none of them chosen (RepositoryLicenseSelector): the license stored from the repository is removed.
 */
final class EnrichmentLicense
{
    // Size of paper_licences.licence
    private const MAX_LENGTH = 255;

    private ?LicenseSpdxResolver $resolver;

    public function __construct(?LicenseSpdxResolver $resolver = null)
    {
        $this->resolver = $resolver;
    }

    /**
     * @param mixed $value license of the enrichment
     * @return int number of stored (or removed) rows
     * @throws Zend_Db_Exception
     */
    public function store(Episciences_Paper $paper, mixed $value): int
    {
        $docId = (int)$paper->getDocid();
        $repoId = $paper->getRepoid();

        if ($docId <= 0 || $repoId <= 0 || Episciences_Paper_LicenceManager::hasLicenceApi($repoId)) {
            return 0;
        }

        $candidates = $this->candidates($value);

        if ($candidates === [] || !self::shouldStore(Episciences_Paper_LicenceManager::getLicenceObjectByDocId($docId), LicenseCodeManager::getCode($docId))) {
            return 0;
        }

        $licence = $this->select($candidates, $paper->isSoftware());

        if ($licence === null) {
            // Several licenses, none of them chosen: a license stored from earlier metadata no longer applies,
            // the journal chooses the license (the "Missing license" alert asks for it)
            return Episciences_Paper_LicenceManager::deleteWithCode($docId);
        }

        $code = $this->resolver()->resolve($licence);

        // Replaces a license from the repository, or copied from the previous version
        return Episciences_Paper_LicenceManager::storeWithCode(['licence' => $licence, 'docid' => $docId, 'sourceId' => $repoId], $code);
    }

    /**
     * License to store: an HTTP(S) URL cleaned like a license fetched from a repository
     * (Episciences_Paper_LicenceManager::cleanLicence()), an SPDX identifier as its SPDX URL; null otherwise.
     * Several values (e.g. several dc:rights, licenses cited by terms of use): the accepted values are chosen from
     * by RepositoryLicenseSelector (a single license, else the only one matching the type of the paper, else none).
     *
     * @param bool $isSoftware the paper is a software: software licenses are preferred to content licenses
     */
    public function normalize(mixed $value, bool $isSoftware = false): ?string
    {
        return $this->select($this->candidates($value), $isSoftware);
    }

    /**
     * @param list<string> $candidates
     */
    private function select(array $candidates, bool $isSoftware): ?string
    {
        return $candidates === [] ? null : (new RepositoryLicenseSelector($this->resolver()))->select($candidates, $isSoftware);
    }

    /**
     * @return list<string> the accepted values, normalized
     */
    private function candidates(mixed $value): array
    {
        $candidates = [];

        foreach (is_array($value) ? $value : [$value] as $one) {
            $licence = $this->normalizeOne($one);

            if ($licence !== null) {
                $candidates[] = $licence;
            }
        }

        return $candidates;
    }

    private function normalizeOne(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }

        $value = trim($value);

        if ($value === '' || mb_strlen($value) > self::MAX_LENGTH) {
            return null;
        }

        if (Episciences_Tools::isHttpUrl($value)) {
            $cleaned = Episciences_Paper_LicenceManager::cleanLicence($value);

            return mb_strlen($cleaned) <= self::MAX_LENGTH ? $cleaned : null;
        }

        $code = $this->resolver()->resolve($value);

        return $code !== LicenseSpdxResolver::NO_ASSERTION ? (new LicenseCode(['code' => $code]))->getReference() : null;
    }

    /**
     * A license chosen by the journal is never replaced
     *
     * @param Episciences_Paper_Licence|null $current raw license of the paper
     * @param false|string|null $currentCode SPDX code of the paper (LicenseCodeManager::getCode())
     */
    public static function shouldStore(?Episciences_Paper_Licence $current, false|string|null $currentCode): bool
    {
        return !Episciences_Paper_LicenceManager::isJournalChoice($current, is_string($currentCode) ? $currentCode : null);
    }

    private function resolver(): LicenseSpdxResolver
    {
        return $this->resolver ??= new LicenseSpdxResolver();
    }
}
