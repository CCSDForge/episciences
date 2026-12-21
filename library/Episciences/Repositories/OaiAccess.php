<?php

declare(strict_types=1);

namespace Episciences\Repositories;

use Ccsd_Error;
use Ccsd_Oai_Client;
use Episciences\AppRegistry;
use Episciences_Oai_Client;
use Episciences_Repositories;
use Episciences_Repositories_ArXiv_SubmissionHooks;

/**
 * OAI-PMH access to a repository, shared by the submission, the update of the metadata of a paper and the
 * editing of its version: the request options of the repository (attempts, timeouts) and its fallback source
 * (DataCite for arXiv) when the OAI-PMH server is unavailable.
 *
 * Only arXiv has options and a fallback source; the other repositories keep the defaults of the OAI client.
 */
final class OaiAccess
{
    /** @var (callable(string): Episciences_Oai_Client)|null client of the tests, null = real client */
    private static $clientFactory = null;

    /**
     * Replaces the OAI-PMH client (tests only); null restores the real client
     * @param (callable(string): Episciences_Oai_Client)|null $factory
     */
    public static function setClientFactory(?callable $factory): void
    {
        self::$clientFactory = $factory;
    }

    /**
     * OAI-PMH client of the repository, with its request options
     */
    public static function createClient(string $baseUrl, int $repoId): Episciences_Oai_Client
    {
        $oai = self::$clientFactory !== null
            ? (self::$clientFactory)($baseUrl)
            : new Episciences_Oai_Client($baseUrl, 'xml');

        self::configureClient($oai, $repoId);

        return $oai;
    }

    /**
     * Applies the request options of the repository (attempts, timeouts) to an OAI-PMH client
     */
    public static function configureClient(Ccsd_Oai_Client $oai, int $repoId): void
    {
        if (!Episciences_Repositories::isFromArxivRepository($repoId)) {
            return;
        }

        $options = Episciences_Repositories_ArXiv_SubmissionHooks::hookOaiRequestOptions();
        $oai->setMaxAttempts($options['maxAttempts']);
        $oai->setRequestTimeout($options['requestTimeout']);
        $oai->setConnectTimeout($options['connectTimeout']);
    }

    /**
     * Data of the document from the fallback source of the repository, after a transient failure of its
     * OAI-PMH server (timeout, rate limiting, HTTP 5xx).
     *
     * @param string $identifier identifier of the document in the repository, without version
     * @return array{record: string, versions: int[], latestVersion: int|null, source: string}|null null when
     *  the failure is not transient, when the repository has no fallback source, or when the fallback source
     *  cannot give the document (logged): the caller keeps the OAI-PMH failure
     */
    public static function loadFallback(Ccsd_Error $oaiError, int $repoId, string $identifier): ?array
    {
        if (
            $identifier === ''
            || !Ccsd_Oai_Client::isTransientFailure($oaiError)
            || !Episciences_Repositories::isFromArxivRepository($repoId)
        ) {
            return null;
        }

        $logger = AppRegistry::getMonoLogger();

        try {
            $fallback = Episciences_Repositories_ArXiv_SubmissionHooks::hookFallbackRecord(['identifier' => $identifier]);
        } catch (Ccsd_Error $fallbackError) {
            $logger?->warning('Fallback record unavailable', [
                'repoId' => $repoId,
                'identifier' => $identifier,
                'error' => $fallbackError->getMessage(),
                'code' => $fallbackError->getCode(),
            ]);
            return null;
        }

        if (!isset($fallback['record']) || $fallback['record'] === '') { // fallback switched off
            return null;
        }

        $logger?->notice('Record loaded from the fallback source', [
            'repoId' => $repoId,
            'identifier' => $identifier,
            'source' => $fallback['source'],
            'oai_error' => $oaiError->getMessage(),
        ]);

        return $fallback;
    }
}
