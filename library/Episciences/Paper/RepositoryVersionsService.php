<?php

namespace Episciences\Paper;

use Ccsd_Error;
use Ccsd_Oai_Client;
use DOMDocument;
use DOMXPath;
use Episciences\AppRegistry;
use Episciences\Repositories\OaiAccess;
use Episciences_Paper;
use Episciences_Repositories;
use Episciences_Repositories_BioMedRxiv;
use Episciences_Repositories_Common;
use Episciences_Repositories_CryptologyePrint_Hooks;
use Episciences_Repositories_Dataverse_Hooks;
use Episciences_Submit;
use Episciences_Tools;
use Exception;

/**
 * Service class handling the retrieval of the versions of a paper that are
 * available in its source repository.
 *
 * Extracted from AdministratepaperController to follow the separation of
 * concerns principle. Each supported repository has its own private method;
 * the public entry point dispatches to the right one depending on the paper's
 * repository.
 */
class RepositoryVersionsService
{
    /** Shown by the version editing form when no version could be read because the repository is unavailable */
    public const string REPOSITORY_UNAVAILABLE_MESSAGE = "L'archive ouverte ne répond pas pour le moment : ses versions n'ont pas pu être lues. Veuillez réessayer plus tard.";

    /** Shown by the version editing form when the document was withdrawn from the repository */
    public const string RECORD_WITHDRAWN_MESSAGE = "Ce document a été retiré de l'archive ouverte : aucune nouvelle version n'est disponible.";

    /** @var callable(string, array): mixed */
    private $apiCaller;

    /** @var callable(string, string): array */
    private $oaiFetcher;

    /** @var callable(string, array): array */
    private $hookCaller;

    /** @var callable(string): string */
    private $dateTimePattern;

    /** @var callable(Ccsd_Error, string): (array{versions: int[]}|null) */
    private $fallbackLoader;

    /** The last getAvailableVersions() found no version because the repository and its fallback source were unavailable */
    private bool $repositoryUnavailable = false;

    /** The last getAvailableVersions() found that the document was withdrawn from the repository */
    private bool $recordWithdrawn = false;

    /**
     * The collaborators are injectable for testability, but default to the real
     * static implementations so the controller can keep instantiating the service
     * with no arguments.
     */
    public function __construct(
        ?callable $apiCaller = null,
        ?callable $oaiFetcher = null,
        ?callable $hookCaller = null,
        ?callable $dateTimePattern = null,
        ?callable $fallbackLoader = null,
    ) {
        $this->apiCaller = $apiCaller ?? [Episciences_Tools::class, 'callApi'];
        $this->oaiFetcher = $oaiFetcher ?? static function (string $baseUrl, string $identifier): array {
            $oai = OaiAccess::createClient($baseUrl, (int)Episciences_Repositories::ARXIV_REPO_ID);
            // The fallback source answers when this request fails: no second attempt, as for the submission
            $oai->setMaxAttempts(1);
            return Episciences_Submit::extractVersionsFromArXivRaw($oai->getArXivRawRecord($identifier));
        };
        $this->fallbackLoader = $fallbackLoader ?? static fn(Ccsd_Error $oaiError, string $arxivId): ?array =>
            OaiAccess::loadFallback($oaiError, (int)Episciences_Repositories::ARXIV_REPO_ID, $arxivId);
        $this->hookCaller = $hookCaller ?? [Episciences_Repositories::class, 'callHook'];
        $this->dateTimePattern = $dateTimePattern ?? [Episciences_Repositories_Common::class, 'getDateTimePattern'];
    }

    public function getAvailableVersions(Episciences_Paper $paper): array
    {
        $this->repositoryUnavailable = false;
        $this->recordWithdrawn = false;
        $repoId = $paper->getRepoid();
        $api = Episciences_Repositories::getApiUrl($repoId);

        if ('' !== $api) {
            $versions = $this->getVersionsFromApi($paper, $repoId, $api);

            // Zenodo returns its own ordering; all other sources are sorted
            if ((int)Episciences_Repositories::ZENODO_REPO_ID === $repoId) {
                return $versions;
            }

            return $this->sortVersions($versions);
        }

        return $this->sortVersions($this->getVersionsFromOaiOrHook($paper, $repoId));
    }

    /**
     * True when the last getAvailableVersions() returned no version because the repository did not answer, or not with
     * a record, and no fallback source did: an empty list then does not mean "no newer version".
     */
    public function isRepositoryUnavailable(): bool
    {
        return $this->repositoryUnavailable;
    }

    /**
     * True when the last getAvailableVersions() returned no version because the document was withdrawn
     */
    public function isRecordWithdrawn(): bool
    {
        return $this->recordWithdrawn;
    }

    /**
     * Delegate version retrieval to the right API client for the repository.
     */
    private function getVersionsFromApi(Episciences_Paper $paper, int $repoId, string $api): array
    {
        if (Episciences_Repositories::isFromHalRepository($repoId)) {
            return $this->getVersionsFromHal($paper, $api);
        }

        if ((int)Episciences_Repositories::ZENODO_REPO_ID === $repoId) {
            return $this->getVersionsFromZenodo($paper);
        }

        if (
            $repoId === (int)Episciences_Repositories::BIO_RXIV_ID ||
            $repoId === (int)Episciences_Repositories::MED_RXIV_ID
        ) {
            return $this->getVersionsFromBioMedRxiv($paper, $api);
        }

        if (Episciences_Repositories::isDataverse($repoId)) {
            return $this->getVersionsFromDataverse($paper, $api);
        }

        return [];
    }

    private function getVersionsFromHal(Episciences_Paper $paper, string $api): array
    {
        $url = $api . '/search/?indent=true&q=' . $paper->getIdentifier() . '&fl=label_xml';

        try {
            $result = ($this->apiCaller)($url);
        } catch (\GuzzleHttp\Exception\GuzzleException $e) {
            trigger_error($e->getMessage());
            return [];
        }

        if (!is_array($result)) {
            return [];
        }

        $docs = $result['response']['docs'] ?? [];

        if (!is_array($docs) || empty($docs)) {
            return [];
        }

        $xml = $docs[array_key_first($docs)]['label_xml'] ?? '';

        if ('' === $xml) {
            return [];
        }

        return $this->extractTeiVersions($xml);
    }

    /**
     * Extract the edition (version) numbers from a HAL TEI record.
     *
     * @return int[]
     */
    private function extractTeiVersions(string $teiXml): array
    {
        $dom = new DOMDocument();
        $loaded = @$dom->loadXML($teiXml);

        if (!$loaded) {
            return [];
        }

        $xpath = new DOMXPath($dom);
        $xpath->registerNamespace('tei', 'http://www.tei-c.org/ns/1.0');

        $versions = [];

        foreach ($xpath->query('//tei:edition') as $node) {
            $editionNumber = $node->getAttribute('n');
            preg_match('/v?(\d+)/', $editionNumber, $matches);

            if (!empty($matches[1])) {
                $versions[] = (int)$matches[1];
            }
        }

        return array_values(array_unique($versions));
    }

    private function getVersionsFromZenodo(Episciences_Paper $paper): array
    {
        // last identifier known to the journal
        $latestIdentifier = $paper->getIdentifier();
        $url = sprintf('https://zenodo.org/api/records/%s/versions', $latestIdentifier);

        $options = [
            'headers' => ['Accept' => 'application/json', 'Content-type' => 'application/json'],
            'query' => ['size' => 25],
            'timeout' => 10,
        ];

        try {
            $result = ($this->apiCaller)($url, $options)['hits']['hits'] ?? [];
        } catch (\GuzzleHttp\Exception\GuzzleException $e) {
            trigger_error($e->getMessage(), E_USER_WARNING);
            return [];
        }

        $versions = [];
        $maxIndex = count($result);

        foreach ($result as $index => $hit) {
            if (!isset($hit['id'])) {
                continue;
            }

            $currentIdentifier = $hit['id'];

            // We only keep IDs that are higher than the last known identifier
            if ($currentIdentifier > $latestIdentifier) {
                $versions[$maxIndex - $index] = $currentIdentifier;
            }
        }

        return $versions;
    }

    private function getVersionsFromBioMedRxiv(Episciences_Paper $paper, string $api): array
    {
        $url = $api . $paper->getIdentifier() . DIRECTORY_SEPARATOR . 'na' . DIRECTORY_SEPARATOR . 'json';

        try {
            $response = ($this->apiCaller)($url);
        } catch (\GuzzleHttp\Exception\GuzzleException $e) {
            trigger_error($e->getMessage());
            return [];
        }
        $messages = [];
        $collection = [];
        if (is_array($response)) {
            $responseMessages = (is_array($response['messages'] ?? null)) ? $response['messages'] : [];
            $messages = $responseMessages[array_key_first($responseMessages)] ?? null;
            $collection = $response['collection'] ?? [];
        }

        $versions = [];

        if (
            isset($messages['status']) &&
            $messages['status'] === Episciences_Repositories_BioMedRxiv::SUCCESS_CODE
        ) {
            foreach ($collection as $index => $values) {
                $versions[$index + 1] = $values['version'];
            }
        }

        return $versions;
    }

    private function getVersionsFromDataverse(Episciences_Paper $paper, string $api): array
    {
        $url = $api . 'datasets/:persistentId/?persistentId=' . $paper->getIdentifier();

        try {
            $response = ($this->apiCaller)($url);
        } catch (\GuzzleHttp\Exception\GuzzleException $e) {
            trigger_error($e->getMessage());
            return [];
        }
        $versions = [];

        if (
            isset($response['status']) &&
            mb_strtolower($response['status']) === Episciences_Repositories_Dataverse_Hooks::SUCCESS_CODE
        ) {
            $latestVersion = (int)($response['data']['latestVersion']['versionNumber'] ?? 1);
            $versionMinorNumber = (int)($response['data']['latestVersion']['versionMinorNumber'] ?? 0);

            while ($latestVersion > 0) {
                $versions[] = $latestVersion . '.' . $versionMinorNumber;
                --$latestVersion;
            }
        }

        return $versions;
    }

    private function getVersionsFromOaiOrHook(Episciences_Paper $paper, int $repoId): array
    {
        $identifier = Episciences_Repositories::getIdentifier($repoId, $paper->getIdentifier());
        $baseUrl = Episciences_Repositories::getBaseUrl($repoId);

        if ((int)Episciences_Repositories::ARXIV_REPO_ID === $repoId) {
            return $this->fetchArXivVersions(
                $baseUrl, $identifier, Episciences_Paper::stripRefusedSuffix((string)$paper->getIdentifier())
            );
        }

        return $this->getVersionsFromHook($paper, $repoId);
    }

    /**
     * Versions from the arXiv OAI-PMH server, or from its fallback source (DataCite) when it is unavailable.
     * DataCite is updated a few hours after the arXiv announcement: a version just online may be missing.
     *
     * @param string $arxivId arXiv identifier without version, asked to the fallback source
     */
    private function fetchArXivVersions(string $baseUrl, string $identifier, string $arxivId): array
    {
        try {
            return ($this->oaiFetcher)($baseUrl, $identifier);
        } catch (Ccsd_Error $oaiError) {
            $fallback = ($this->fallbackLoader)($oaiError, $arxivId);
            if ($fallback !== null) {
                return array_map('strval', $fallback['versions']);
            }
            $this->recordWithdrawn = self::isWithdrawal($oaiError);
            $this->repositoryUnavailable = Ccsd_Oai_Client::isTransientFailure($oaiError);
            trigger_error($oaiError->getMessage());
            return [];
        } catch (Exception $e) {
            trigger_error($e->getMessage());
            return [];
        }
    }

    private static function isWithdrawal(Ccsd_Error $e): bool
    {
        return $e->getMessage() === Ccsd_Error::RECORD_WITHDRAWN_CODE;
    }

    private function getVersionsFromHook(Episciences_Paper $paper, int $repoId): array
    {
        try {
            $hookApiRecord = ($this->hookCaller)('hookApiRecords', [
                'identifier' => $paper->getConcept_identifier(),
                'repoId' => $paper->getRepoid()
            ]);
        } catch (Ccsd_Error $e) {
            // Only an unknown or a withdrawn document has no version to read: after any other answer, one may exist
            $this->recordWithdrawn = self::isWithdrawal($e);
            $this->repositoryUnavailable = !$this->recordWithdrawn
                && !str_starts_with($e->getMessage(), Ccsd_Error::ID_DOES_NOT_EXIST_CODE);
            AppRegistry::getMonoLogger()?->warning('Versions not read: ' . $e->getMessage(), ['docid' => $paper->getDocid()]);
            return [];
        }

        if ((int)Episciences_Repositories::CRYPTOLOGY_EPRINT !== $repoId) {
            return [];
        }

        $latestVersionDateTime = $hookApiRecord[Episciences_Repositories_CryptologyePrint_Hooks::UPDATE_DATETIME] ?? null;
        $previousPaperVersionDateTime = ($this->dateTimePattern)($paper->getIdentifier());
        $latestIdentifier = sprintf('%s/%s', $paper->getConcept_identifier(), $latestVersionDateTime);

        // This behavior is intentional because a submission without a specific version is the most recent version.
        // If the paper does not yet have a datetime in its identifier, getDateTimePattern() returns ''.
        if ($latestVersionDateTime > $previousPaperVersionDateTime) {
            return [$latestIdentifier];
        }

        return [];
    }

    private function sortVersions(array $versions): array
    {
        arsort($versions);
        return $versions;
    }
}
