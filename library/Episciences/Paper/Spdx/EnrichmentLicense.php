<?php

namespace Episciences\Paper\Spdx;

use Episciences_Paper;
use Episciences_Paper_Licence;
use Episciences_Paper_LicenceManager;
use Zend_Db_Exception;

/**
 * License found in the enrichment of a record (Episciences_Repositories_Common::LICENSE_ENRICHMENT).
 *
 * Only used for the repositories whose license is not fetched by Episciences_Paper_LicenceManager:
 * for the other ones, the license fetched from the repository prevails.
 * Stored like a license fetched from a repository: raw license and SPDX code; never replaces
 * a license chosen by the journal (Episciences_Paper_LicenceManager::isJournalChoice()).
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
     * @return int number of stored rows
     * @throws Zend_Db_Exception
     */
    public function store(Episciences_Paper $paper, mixed $value): int
    {
        $docId = (int)$paper->getDocid();
        $repoId = $paper->getRepoid();

        if ($docId <= 0 || $repoId <= 0 || Episciences_Paper_LicenceManager::hasLicenceApi($repoId)) {
            return 0;
        }

        $licence = $this->normalize($value);

        if ($licence === null || !self::shouldStore(Episciences_Paper_LicenceManager::getLicenceObjectByDocId($docId), LicenseCodeManager::getCode($docId))) {
            return 0;
        }

        // Replaces a license from the repository, or copied from the previous version
        $stored = Episciences_Paper_LicenceManager::insertOrFail([['licence' => $licence, 'docid' => $docId, 'sourceId' => $repoId]]);

        $code = $this->resolver()->resolve($licence);

        if ($code !== LicenseSpdxResolver::NO_ASSERTION) {
            (new LicenseCode(['code' => $code, 'docid' => $docId]))->save();
        } else {
            // A code left from a previous license would replace the new one (see Episciences_Paper::getLicence())
            LicenseCodeManager::delete($docId);
        }

        return $stored;
    }

    /**
     * License to store: an HTTP(S) URL as is, an SPDX identifier as its SPDX URL; null otherwise
     */
    public function normalize(mixed $value): ?string
    {
        if (is_array($value)) {
            // e.g. several dc:rights: the first one
            $value = reset($value);
        }

        if (!is_string($value)) {
            return null;
        }

        $value = trim($value);

        if ($value === '' || mb_strlen($value) > self::MAX_LENGTH) {
            return null;
        }

        if (self::isHttpUrl($value)) {
            return $value;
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

    private static function isHttpUrl(string $value): bool
    {
        if (filter_var($value, FILTER_VALIDATE_URL) === false) {
            return false;
        }

        $scheme = strtolower((string)parse_url($value, PHP_URL_SCHEME));

        return $scheme === 'http' || $scheme === 'https';
    }
}
