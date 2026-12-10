<?php

use Episciences\Paper\Spdx\LicenseCode;
use Episciences\Paper\Spdx\LicenseCodeManager;
use Episciences\Paper\Spdx\LicenseSpdxResolver;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Exception\GuzzleException;
use Psr\Cache\InvalidArgumentException as InvalidArgumentExceptionAlias;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Episciences\Paper\WriteFailure;

class Episciences_Paper_LicenceManager
{
    public const ONE_MONTH = 3600 * 24 * 31;
    const ARXIV_DOI_PREFIX = Episciences_Repositories_Common::ARXIV_DOI_PREFIX;
    const ZENODO_DOI_PREFIX = Episciences_Repositories_Common::ZENODO_DOI_PREFIX;
    const DATACITE_DOI_API = Episciences_Repositories_Common::DATACITE_DOI_API;

    /**
     * Statements that a repository returns as a license although they grant no license to the readers:
     * HAL "Copyright - All rights reserved". Stored as the repository returns them (they stay replaceable by the
     * repository), but read as no license: neither shown nor exported as the license of the paper.
     * Written without scheme, in lowercase and without final slash (see isNonLicense()).
     */
    public const NON_LICENSES = [
            'hal.science/licences/copyright',
            'hal.archives-ouvertes.fr/licences/copyright',
    ];

    /**
     * Raw license of a paper that the journal has chosen to leave without license (SPDX "NONE").
     * Stored in T_PAPER_LICENCES only, never as a license code: read as no license (see getLicenceByDocId()),
     * and never replaced by the license of the repository (see isPreviouslyUpdatedManually()).
     */
    public const NO_LICENSE = 'NONE';

    /**
     * Label of the "No license" choice, in the license form and on the paper management page, also shown there for
     * the HAL copyright notice (see isAllRightsReserved()): the paper is protected by copyright, unlike a paper whose
     * license is missing. Not shown to the readers (the public paper page shows no license).
     */
    public const NO_LICENSE_LABEL = 'Aucune licence (tous droits réservés)';

    /**
     * @param string|int $repoId
     * @param string $identifier
     * @param float $version
     * @return string
     * @throws GuzzleException
     * @throws InvalidArgumentExceptionAlias
     */
    public static function getApiResponseByRepoId($repoId, string $identifier, float $version): string
    {
        if (empty(trim($identifier))) {
            return '';
        }

        $repoId = (string)$repoId;

        $response = match ($repoId) {
            Episciences_Repositories::HAL_REPO_ID => self::getLicenceFromTeiHal($identifier, $version),
            Episciences_Repositories::ARXIV_REPO_ID => self::getDataciteLicence(self::ARXIV_DOI_PREFIX . $identifier),
            Episciences_Repositories::ZENODO_REPO_ID => self::getDataciteLicence(self::ZENODO_DOI_PREFIX . $identifier),
            Episciences_Repositories::ARCHE_ID => self::getLicenceFromArcheDatacite($identifier),
            Episciences_Repositories::BAOBAB_REPO_ID => self::getLicenceFromBaobab($identifier),
            default => ''
        };

        if (self::shouldRateLimit($repoId)) {
            self::applyRateLimit();
        }

        return $response;
    }

    /**
     * Check if rate limiting should be applied for the given repository
     *
     * @param string $repoId
     * @return bool
     */
    private static function shouldRateLimit(string $repoId): bool
    {
        return in_array($repoId, [
                Episciences_Repositories::ARXIV_REPO_ID,
                Episciences_Repositories::ZENODO_REPO_ID,
                Episciences_Repositories::ARCHE_ID
        ], true);
    }

    /**
     * Apply rate limiting to avoid overwhelming external APIs
     */
    private static function applyRateLimit(): void
    {
        sleep(1);
    }

    /**
     * Get license information from DataCite API
     *
     * @param string $doiIdentifier
     * @return string
     * @throws GuzzleException
     */
    private static function getDataciteLicence(string $doiIdentifier): string
    {
        $url = self::DATACITE_DOI_API . $doiIdentifier;
        return self::callApiForLicenceByRepoId($url);
    }

    /**
     * @param string $identifier
     * @param int $version
     * @return string
     * @throws InvalidArgumentExceptionAlias
     */
    public static function getLicenceFromTeiHal(string $identifier, int $version): string
    {
        $cacheTeiHal = Episciences_Hal_TeiCacheManager::fetchAndGet($identifier, $version);
        $xmlString = simplexml_load_string($cacheTeiHal);
        $licence = '';
        if (isset($xmlString->text->body->listBibl->biblFull->publicationStmt->availability->licence, $xmlString->text->body->listBibl->biblFull->publicationStmt->availability->licence->attributes()->target)) {
            $licence = (string)$xmlString->text->body->listBibl->biblFull->publicationStmt->availability->licence->attributes()->target;
            return self::cleanLicence($licence);
        }
        return $licence;
    }

    /**
     * True if the raw license is NONE (no license, chosen by the journal); case and spaces ignored
     */
    public static function isNoLicense(string $licence): bool
    {
        return strcasecmp(trim($licence), self::NO_LICENSE) === 0;
    }

    /**
     * True if the journal has chosen to leave the paper without license: raw license NONE and no license code
     */
    public static function isNoLicenseChosen(?int $docId): bool
    {
        $row = self::fetchRawLicenseWithoutCode($docId);

        return $row !== null && self::isNoLicense($row);
    }

    /**
     * True if the paper is without license but protected by copyright ("all rights reserved"), with no license code:
     * - "No license", chosen by the journal (raw license NONE, see isNoLicenseChosen());
     * - or a repository statement that grants no license (HAL copyright notice, see NON_LICENSES), which stays
     *   replaceable by the repository and still asks the editorial staff for a license.
     */
    public static function isAllRightsReserved(?int $docId): bool
    {
        $row = self::fetchRawLicenseWithoutCode($docId);

        return $row !== null && (self::isNoLicense($row) || self::isNonLicense($row));
    }

    /**
     * Raw license of the paper when it has no license code (a code takes precedence); null otherwise
     */
    private static function fetchRawLicenseWithoutCode(?int $docId): ?string
    {
        if (!$docId) {
            return null;
        }

        $db = Zend_Db_Table_Abstract::getDefaultAdapter();

        if (!$db) {
            return null;
        }

        $row = $db->fetchRow(
                $db->select()
                        ->from(['pl' => T_PAPER_LICENCES], ['pl.licence'])
                        ->joinLeft(['c' => T_PAPER_LICENSE_CODE], 'c.docid = pl.docid', ['c.code'])
                        ->where('pl.docid = ?', $docId)
        );

        return is_array($row) && $row['code'] === null ? (string)$row['licence'] : null;
    }

    /**
     * Records the choice of the journal to leave the paper without license, in a single transaction (the caller's one
     * if a transaction is already open):
     * - raw license NONE with the user, the row being created if there is none (protects it from the enrichment);
     * - license code removed (it would take precedence);
     * - change recorded in the paper history, shown as "no license".
     *
     * Choosing a license afterwards replaces this choice, from the license form of the paper page or with
     * papers:licenses --update --force, like any other choice of the journal. papers:licenses --resolve and
     * --update without --force leave it untouched, and so does the enrichment.
     *
     * @return bool false if the paper was already without license by choice (nothing is written)
     * @throws Zend_Db_Exception
     */
    public static function saveNoLicense(Episciences_Paper $paper, int $uid, string $fullName = ''): bool
    {
        $docId = (int)$paper->getDocid();

        if ($docId < 1) {
            throw new InvalidArgumentException('The paper has no docid.');
        }

        if (self::isNoLicenseChosen($docId)) {
            return false;
        }

        $code = LicenseCodeManager::getCode($docId);
        $previousLicense = is_string($code) && $code !== '' ? $code : (string)self::getLicenceObjectByDocId($docId)?->getLicence();

        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $connection = $db->getConnection();
        $ownsTransaction = !($connection instanceof PDO && $connection->inTransaction());

        try {
            if ($ownsTransaction) {
                $db->beginTransaction();
            }

            self::insertOrFail(new Episciences_Paper_Licence([
                    'licence' => self::NO_LICENSE,
                    'docid' => $docId,
                    'sourceId' => (int)Episciences_Repositories::EPISCIENCES_REPO_ID,
                    'uid' => $uid
            ]));

            LicenseCodeManager::deleteByDocId($docId);

            $paper->log(Episciences_Paper_Logger::CODE_LICENSE_UPDATED, $uid, [
                    'user' => ['uid' => $uid, 'fullname' => $fullName],
                    'previousLicense' => $previousLicense,
                    'newLicense' => ''
            ]);

            if ($ownsTransaction) {
                $db->commit();
            }
        } catch (Throwable $e) {
            if ($ownsTransaction) {
                $db->rollBack();
            }

            throw $e;
        }

        return true;
    }

    /**
     * @param string $identifier
     * @return string
     */
    public static function getLicenceFromArcheDatacite(string $identifier): string
    {
        $client = new Client();
        try {
            $response = $client->get(Episciences_Repositories_ARCHE_Hooks::ARCHE_OAI_PMH_API . $identifier);
        } catch (GuzzleException $e) {
            trigger_error($e->getMessage(), E_USER_WARNING);
            return '';
        }

        $xmlString = $response->getBody()->getContents();
        libxml_use_internal_errors(true);
        $metadata = simplexml_load_string($xmlString);
        libxml_clear_errors();
        if ($metadata === false) {
            trigger_error('Invalid XML', E_USER_WARNING);
            return '';
        }

        // Register namespaces for OAI-PMH and DataCite
        $metadata->registerXPathNamespace('oai', 'http://www.openarchives.org/OAI/2.0/');
        $metadata->registerXPathNamespace('datacite', 'http://datacite.org/schema/kernel-3');
        // Extract license information
        $rightsNodes = $metadata->xpath('//datacite:rightsList/datacite:rights');
        $license = '';
        if (!empty($rightsNodes)) {
            $rightsNode = $rightsNodes[0];
            $license = (string)$rightsNode['rightsURI'] ?: (string)$rightsNode;
        }

        return self::cleanLicence($license);
    }


    /**
     * BAOBAB (InvenioRDM) exposes the licence in its REST JSON; no DataCite DOI
     * exists to query the DataCite API with, unlike Zenodo. Not rate limited:
     * in PapersManager::updateRecordData(), the record was just fetched in the
     * same process, which fetchRecord() then returns without a new request.
     *
     * @param string $identifier the InvenioRDM record id
     * @return string
     */
    public static function getLicenceFromBaobab(string $identifier): string
    {
        try {
            $json = Episciences_Repositories_BAOBAB_Hooks::fetchRecord($identifier);
        } catch (GuzzleException $e) {
            trigger_error($e->getMessage(), E_USER_WARNING);
            return '';
        }

        if ($json === null) {
            return '';
        }

        return self::cleanLicence(Episciences_Repositories_BAOBAB_Hooks::extractLicenceUrl($json));
    }


    /**
     * @param string $licence
     * @return string
     */
    public static function cleanLicence(string $licence): string
    {
        $urlReplacements = [
                'http://hal.archives-ouvertes.fr/licences/etalab/' => 'https://raw.githubusercontent.com/DISIC/politique-de-contribution-open-source/master/LICENSE',
                'http://hal.archives-ouvertes.fr/licences/publicDomain/' => 'https://creativecommons.org/publicdomain/zero/1.0',
        ];

        $ccPatterns = [
                '/http:\/\/creativecommons\.org\/licenses\/by\/$/' => 'https://creativecommons.org/licenses/by/4.0',
                '/http:\/\/creativecommons\.org\/licenses\/by-nc-sa\/$/' => 'https://creativecommons.org/licenses/by-nc-sa/4.0',
                '/http:\/\/creativecommons\.org\/licenses\/by-sa\/$/' => 'https://creativecommons.org/licenses/by-sa/4.0',
                '/http:\/\/creativecommons\.org\/licenses\/by-nd\/$/' => 'https://creativecommons.org/licenses/by-nd/4.0',
                '/http:\/\/creativecommons\.org\/licenses\/by-nc\/$/' => 'https://creativecommons.org/licenses/by-nc/4.0',
                '/http:\/\/creativecommons\.org\/licenses\/by-nc-nd\/$/' => 'https://creativecommons.org/licenses/by-nc-nd/4.0',
        ];

        $licence = str_replace(array_keys($urlReplacements), array_values($urlReplacements), $licence);

        $licence = preg_replace(array_keys($ccPatterns), array_values($ccPatterns), $licence);

        $licence = str_replace('http://', 'https://', $licence);
        $licence = preg_replace('/\/legalcode$/', '', $licence);

        return rtrim($licence, '/');
    }

    /**
     * @param $url
     * @return string
     * @throws GuzzleException
     */
    public static function callApiForLicenceByRepoId($url): string
    {
        $client = new Client();
        try {
            return $client->get($url, [
                    'headers' => [
                            'User-Agent' => 'CCSD Episciences support@episciences.org',
                            'Content-Type' => 'application/json',
                            'Accept' => 'application/json'
                    ]
            ])->getBody()->getContents();
        } catch (ClientException $e) {
            trigger_error('Api call error: ' . $url);
            return "";
        }

    }

    /**
     * A database failure is reported as a warning (see insert())
     *
     * @throws JsonException|InvalidArgumentExceptionAlias
     */
    public static function insertLicenceFromApiByRepoId(string $repoId, string $callArrayResp, int $docId, string $identifier): int
    {
        return self::storeLicenceFromApi($repoId, $callArrayResp, $docId, $identifier, false);
    }

    /**
     * Same as insertLicenceFromApiByRepoId(), but a database failure is thrown:
     * the update of the metadata of a paper reports it (Episciences_PapersManager::updateRecordData())
     *
     * @throws JsonException|InvalidArgumentExceptionAlias|Zend_Db_Exception
     */
    public static function insertLicenceFromApiByRepoIdOrFail(string $repoId, string $callArrayResp, int $docId, string $identifier): int
    {
        return self::storeLicenceFromApi($repoId, $callArrayResp, $docId, $identifier, true);
    }

    /**
     * @param bool $orFail true: a database failure is thrown, false: reported as a warning
     * @throws JsonException|InvalidArgumentExceptionAlias|Zend_Db_Exception
     */
    private static function storeLicenceFromApi(string $repoId, string $callArrayResp, int $docId, string $identifier, bool $orFail): int
    {
        if (empty($callArrayResp)) {
            return 0;
        }

        if (self::isPreviouslyUpdatedManually($docId)) {
            return 0;
        }

        $licenceData = self::extractLicenceData($repoId, $callArrayResp);

        if ($licenceData === null) {
            self::cacheEmptyResult($identifier);
            return 0;
        }

        self::cacheLicenceData($identifier, $licenceData['cacheData']);

        $licences = [
                [
                        'licence' => $licenceData['licence'],
                        'docid' => $docId,
                        'sourceId' => $licenceData['sourceId']
                ]
        ];
        $paperLicenseResult = $orFail ? self::insertOrFail($licences) : self::insert($licences);

        // Insert also into "paper_license_code" if the license code has an SPDX equivalent
        // A failure here must not abort the paper submission: the paper row is already saved
        try {
            $resolved = (new LicenseSpdxResolver())->resolve($licenceData['licence']);

            if ($resolved !== LicenseSpdxResolver::NO_ASSERTION) {

                (new LicenseCode([
                        'code' => $resolved,
                        'docid' => $docId
                ]))->save();

            }
        } catch (Throwable $e) {
            trigger_error(sprintf('SPDX license resolution failed for docid %d: %s', $docId, $e->getMessage()), E_USER_WARNING);
        }

        return $paperLicenseResult;
    }

    /**
     * @param string $repoId
     * @param string $callArrayResp
     * @return array|null
     * @throws JsonException
     */
    private static function extractLicenceData(string $repoId, string $callArrayResp): ?array
    {
        $result = null;

        if ($repoId === Episciences_Repositories::ARXIV_REPO_ID || $repoId === Episciences_Repositories::ZENODO_REPO_ID) {
            $result = self::extractDataciteLicenceData($callArrayResp);
        } elseif ($repoId === Episciences_Repositories::HAL_REPO_ID) {
            $result = [
                    'licence' => $callArrayResp,
                    'sourceId' => Episciences_Repositories::HAL_REPO_ID,
                    'cacheData' => $callArrayResp
            ];
        } elseif ($repoId === Episciences_Repositories::ARCHE_ID) {
            $result = [
                    'licence' => $callArrayResp,
                    'sourceId' => Episciences_Repositories::ARCHE_ID,
                    'cacheData' => $callArrayResp
            ];
        } elseif ($repoId === Episciences_Repositories::BAOBAB_REPO_ID) {
            $result = [
                    'licence' => $callArrayResp,
                    'sourceId' => Episciences_Repositories::BAOBAB_REPO_ID,
                    'cacheData' => $callArrayResp
            ];
        }

        return $result;
    }

    /**
     * @param string $callArrayResp
     * @return array|null
     * @throws JsonException
     */
    private static function extractDataciteLicenceData(string $callArrayResp): ?array
    {
        $licenceArray = json_decode($callArrayResp, true, 512, JSON_THROW_ON_ERROR);

        if (!isset($licenceArray['data']['attributes']['rightsList'][0]['rightsUri'])) {
            return null;
        }

        $rightsData = $licenceArray['data']['attributes']['rightsList'][0];
        $licenceUri = $rightsData['rightsUri'];

        return [
                'licence' => self::cleanLicence($licenceUri),
                'sourceId' => Episciences_Repositories::DATACITE_REPO_ID,
                'cacheData' => $rightsData
        ];
    }

    /**
     * @param string $identifier
     * @param mixed $data
     * @throws InvalidArgumentExceptionAlias
     * @throws JsonException
     */
    private static function cacheLicenceData(string $identifier, $data): void
    {
        $cleanID = md5($identifier);
        $cache = new FilesystemAdapter('enrichmentLicences', self::ONE_MONTH, dirname(APPLICATION_PATH) . '/cache/');
        $cacheItem = $cache->getItem($cleanID . "_licence.json");
        $cacheItem->expiresAfter(self::ONE_MONTH);
        $cacheItem->set(json_encode($data, JSON_THROW_ON_ERROR));
        $cache->save($cacheItem);
    }

    /**
     * @param string $identifier
     * @throws InvalidArgumentExceptionAlias
     * @throws JsonException
     */
    private static function cacheEmptyResult(string $identifier): void
    {
        self::cacheLicenceData($identifier, [""]);
    }

    /**
     * A database failure is reported as a warning (with the method), not thrown
     *
     * @param array|Episciences_Paper_Licence $licences
     * @param bool $force : overwrite the previous license
     * @return int
     */

    public static function insert(array|Episciences_Paper_Licence $licences, bool $force = true): int
    {
        return WriteFailure::reportAsWarning(__METHOD__, static fn(): int => self::insertOrFail($licences, $force));
    }

    /**
     * Same as insert(), but a database failure is thrown
     *
     * @param array|Episciences_Paper_Licence $licences
     * @param bool $force : overwrite the previous license
     * @throws Zend_Db_Exception
     */
    public static function insertOrFail(array|Episciences_Paper_Licence $licences, bool $force = true): int
    {
        if (!$force) {
            return 0;
        }

        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $values = [];
        $affectedRows = 0;

        // Normalize to array
        $licences = is_array($licences) ? $licences : [$licences];

        foreach ($licences as $licence) {
            // Ensure proper object type
            if (!($licence instanceof Episciences_Paper_Licence)) {
                $licence = new Episciences_Paper_Licence($licence);
            }


            $values[] = sprintf(
                    '(%s, %s, %s,%s)',
                    $db->quote($licence->getLicence()),
                    $db->quote($licence->getDocid()),
                    $db->quote($licence->getSourceId()),
                    self::formatValue($db, $licence->getUid())
            );
        }

        if (!empty($values)) {
            $sql = sprintf(
                    'INSERT INTO %s (`licence`,`docid`,`source_id`,`uid`) VALUES %s AS new_row ON DUPLICATE KEY UPDATE `licence`=new_row.licence, `uid`=new_row.uid ',
                    $db->quoteIdentifier(T_PAPER_LICENCES),
                    implode(', ', $values)
            );

            $result = $db->query($sql);
            $affectedRows = $result->rowCount();
        }

        return $affectedRows;
    }

    private static function formatValue(Zend_Db_Adapter_Abstract $db, $value): string
    {
        return $value !== null && $value !== '' ? $db->quote($value) : 'NULL';
    }

    public static function getLicenceByDocId(int $docId = null): string
    {

        if (!$docId) {
            return '';
        }

        $db = Zend_Db_Table_Abstract::getDefaultAdapter();

        // The license may be stored as an SPDX code in T_PAPER_LICENSE_CODE,
        // even when there is no raw licence row in T_PAPER_LICENCES.
        $sql = $db->select()
            ->from(['c' => T_PAPER_LICENSE_CODE], ['c.code'])
            ->joinLeft(['pl' => T_PAPER_LICENCES], 'pl.docid = c.docid', ['pl.licence'])
            ->where('c.docid = ?', $docId);
        $result = $db->fetchRow($sql);

        if (isset($result['code'])) {
            return (new LicenseCode(['code' => $result['code']]))->getReference();
        }

        // Fall back to the raw licence stored in T_PAPER_LICENCES, read as no license when it is NONE (no license, chosen
        // by the journal) or a statement that grants no license (HAL copyright notice)
        $result = $db->fetchRow(self::getLicenceByDocIdQuery($docId, ['licence']));
        $licence = (string)($result['licence'] ?? '');

        return self::isNoLicense($licence) || self::isNonLicense($licence) ? '' : $licence;

    }

    /**
     * True if the URL grants no license to the readers (see NON_LICENSES).
     * The scheme, the case and the final slash are ignored.
     */
    public static function isNonLicense(string $licence): bool
    {
        $normalized = (string)preg_replace('~^https?://(www\.)?~', '', strtolower(trim($licence)));

        return in_array(rtrim($normalized, '/'), self::NON_LICENSES, true);
    }

    public static function deleteLicenceByDocId(int $docId): bool
    {
        if ($docId < 1) {
            return false;
        }

        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        return $db->delete(T_PAPER_LICENCES, ['docid = ?' => $docId]) > 0;

    }

    private static function getLicenceByDocIdQuery(int $docId = null, string|array $field = '*'): ?Zend_Db_Select
    {
        if (!$docId) {
            return null;
        }

        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        return $db?->select()->from(['pl' => T_PAPER_LICENCES], $field)->where('pl.docid = ? ', $docId);
    }

    public static function getLicenceObjectByDocId(int $docId = null): ?Episciences_Paper_Licence
    {
        if (!$docId) {
            return null;
        }

        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $sql = self::getLicenceByDocIdQuery($docId);
        $result = $db?->fetchAll($sql)[0] ?? [];

        return !empty($result) ? new Episciences_Paper_Licence($result) : null;

    }


    /**
     * True if the license must not be replaced by the license of the repository: saved by a user,
     * or left without license by the journal (NONE)
     */
    private static function isPreviouslyUpdatedManually($docId): bool
    {
        $licence = self::getLicenceObjectByDocId($docId);

        return $licence !== null && ($licence->getUid() > 0 || self::isNoLicense((string)$licence->getLicence()));
    }
}
