<?php
declare(strict_types=1);

namespace Episciences\Api;

use Closure;
use Episciences_DoiTools;
use JsonException;
use Psr\Cache\InvalidArgumentException;

/**
 * OpenAlex REST API client.
 *
 * Cache namespace : enrichmentCitations
 * Cache keys     : sha1(Episciences_DoiTools::toKey($doi)) . '_citationsMetadatas.json' (metadata of a work)
 *                  sha1(Episciences_DoiTools::toKey($doi)) . '_openAlexWorkId.json'     (DOI -> work ID, found only)
 *                  sha1($workId) . '_citedBy.json'                                       (works citing a work, one week)
 *
 * @phpstan-type OaLocation array{source: array<string, mixed>|null, is_oa: bool, landing_page_url?: string, source_title?: string}
 * @phpstan-type OaInfo array{source_title: string, oa_link: string}
 */
class OpenAlexApiClient extends AbstractApiClient
{
    private const CACHE_KEY_SUFFIX = '_citationsMetadatas.json';
    private const WORK_ID_CACHE_KEY_SUFFIX = '_openAlexWorkId.json';
    private const CITED_BY_CACHE_KEY_SUFFIX = '_citedBy.json';
    private const CITING_WORKS_PER_PAGE = 200;
    // 50 pages of 200 works: far above the citation count of any Episciences paper.
    private const CITING_WORKS_MAX_PAGES = 50;
    private const SELECT_FIELDS = [
        'title',
        'authorships',
        'open_access',
        'biblio',
        'primary_location',
        'locations',
        'publication_year',
        'best_oa_location',
        // OpenAlex no longer returns type_crossref: see CitingWorkType::fromOpenAlex()
        'type',
    ];
    public const UNWANTED_HAL_STRINGS = ['HAL (Le Centre pour la Communication Scientifique Directe)'];

    /**
     * Fetch OpenAlex metadata for a DOI.
     *
     * @return array<string, mixed>|null null means API error (not cached); array may be empty on no-data.
     * @throws InvalidArgumentException
     */
    public function fetchMetadata(string $doi): ?array
    {
        return $this->remember($this->metadataCacheKey($doi), fn (): ?array => $this->getJson(
            $this->buildUrl('https://doi.org/' . self::encodeDoiPath($doi), ['select' => implode(',', self::SELECT_FIELDS)]),
            'DOI ' . $doi
        ));
    }

    /**
     * OpenAlex work ID ("W123") of a DOI.
     *
     * @return string|null "W..." when found (cached), '' when OpenAlex does not know the DOI yet
     *                     (not cached: a paper just published is indexed a few days later),
     *                     null on API error (not cached)
     * @throws InvalidArgumentException
     */
    public function resolveWorkId(string $doi): ?string
    {
        $work = $this->remember(
            sha1(Episciences_DoiTools::toKey($doi)) . self::WORK_ID_CACHE_KEY_SUFFIX,
            fn (): ?array => $this->getJson(
                $this->buildUrl('doi:' . self::encodeDoiPath(Episciences_DoiTools::normalize($doi)), ['select' => 'id']),
                'DOI ' . $doi,
                new HttpRetryPolicy(notFoundAsEmpty: true)
            ),
            cacheEmpty: false
        );

        if ($work === null) {
            return null;
        }

        return self::shortWorkId((string) ($work['id'] ?? ''));
    }

    /**
     * Works that cite the given OpenAlex work (all pages), with the fields of fetchMetadata() plus id and doi.
     * The metadata cache of every citing work that has a DOI is filled on the way.
     * The list is cached for one week only, so that new citing works appear soon.
     *
     * @return list<array<string, mixed>>|null null on API error (nothing cached), [] when nothing cites the work
     * @throws InvalidArgumentException
     */
    public function fetchCitingWorks(string $workId): ?array
    {
        /** @var list<array<string, mixed>>|null $works */
        $works = $this->remember(sha1($workId) . self::CITED_BY_CACHE_KEY_SUFFIX, function () use ($workId): ?array {
            $fetched = $this->fetchAllCitingPages($workId);
            if ($fetched !== null) {
                $this->prefillMetadataCache($fetched);
            }
            return $fetched;
        }, ttl: self::ONE_WEEK);

        return $works;
    }

    /**
     * Short OpenAlex ID ("W123") from the full one ("https://openalex.org/W123"), '' when there is none.
     */
    public static function shortWorkId(string $id): string
    {
        return preg_match('~(W\d+)$~', $id, $matches) === 1 ? $matches[1] : '';
    }

    /**
     * Follow the cursor pagination of the "cites:" filter.
     *
     * @return list<array<string, mixed>>|null null if any page fails
     */
    private function fetchAllCitingPages(string $workId): ?array
    {
        // id, doi: deduplication keys
        $select = implode(',', [...self::SELECT_FIELDS, 'id', 'doi']);
        $works  = [];
        $cursor = '*';

        for ($page = 1; $page <= self::CITING_WORKS_MAX_PAGES; $page++) {
            $response = $this->getJson($this->buildUrl('', [
                'filter'   => 'cites:' . $workId,
                'per-page' => self::CITING_WORKS_PER_PAGE,
                'cursor'   => $cursor,
                'select'   => $select,
            ]), 'works citing ' . $workId);

            $results = $response['results'] ?? null;
            if (!is_array($results)) {
                return null;
            }

            foreach ($results as $work) {
                if (is_array($work)) {
                    $works[] = $work;
                }
            }

            $cursor = $response['meta']['next_cursor'] ?? null;
            if ($results === [] || !is_string($cursor) || $cursor === '') {
                return $works;
            }
        }

        $this->logger->warning('OpenAlex: more than ' . count($works) . ' works cite ' . $workId . ', list truncated');
        return $works;
    }

    /**
     * Save each citing work under its metadata cache key, so that fetchMetadata() needs no request.
     * Existing entries are kept.
     *
     * @param list<array<string, mixed>> $works
     * @throws InvalidArgumentException
     */
    private function prefillMetadataCache(array $works): void
    {
        foreach ($works as $work) {
            $doi = Episciences_DoiTools::normalize((string) ($work['doi'] ?? ''));
            if ($doi === '') {
                continue;
            }
            $key = $this->metadataCacheKey($doi);
            if ($this->getCached($key) === null) {
                $this->saveToCache($key, (string) json_encode($work, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
            }
        }
    }

    /**
     * Percent-encode a DOI for an URL path, keeping its "/": "#", "?" or "&" in a DOI would
     * otherwise cut or corrupt the query string.
     */
    private static function encodeDoiPath(string $doi): string
    {
        return implode('/', array_map(rawurlencode(...), explode('/', $doi)));
    }

    /**
     * Cache key of the metadata of a work, shared by every spelling of its DOI.
     */
    private function metadataCacheKey(string $doi): string
    {
        return sha1(Episciences_DoiTools::toKey($doi)) . self::CACHE_KEY_SUFFIX;
    }

    /**
     * Build an OpenAlex works URL: OPENALEX_APIURL . $path, with mailto and, when set, api_key.
     *
     * @param array<string, string|int> $query
     */
    private function buildUrl(string $path, array $query = []): string
    {
        $query['mailto'] = OPENALEX_MAILTO;
        // @phpstan-ignore notIdentical.alwaysTrue
        if (defined('OPENALEX_APIKEY') && (string) constant('OPENALEX_APIKEY') !== '') {
            $query['api_key'] = (string) constant('OPENALEX_APIKEY');
        }

        // An empty path targets the works list itself: "/works", not "/works/".
        $base = $path === '' ? rtrim(OPENALEX_APIURL, '/') : OPENALEX_APIURL . $path;

        return $base . '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * GET an OpenAlex URL and decode the JSON object.
     * Returns null (logged) on HTTP error or invalid JSON, [] for a 404 when the policy maps it
     * to an empty body. Never logs the URL (it may carry api_key).
     *
     * @return array<mixed>|null
     */
    private function getJson(string $url, string $context, HttpRetryPolicy $policy = new HttpRetryPolicy()): ?array
    {
        $this->throttle();
        $body = $this->getWithRetry($url, $this->defaultHeaders(), 'OpenAlex', $context, $policy);
        if ($body === null) {
            return null;
        }
        if ($body === '') {
            return $policy->notFoundAsEmpty ? [] : null;
        }

        $decoded = $this->decode($body);
        if ($decoded === null) {
            $this->logger->error('OpenAlex API invalid JSON for ' . $context);
        }

        return $decoded;
    }

    /**
     * Return the cached array for $key, otherwise call $fetch() and cache its result when not null
     * (and not empty, unless $cacheEmpty).
     *
     * @param Closure(): (array<mixed>|null) $fetch
     * @return array<mixed>|null
     * @throws InvalidArgumentException
     */
    private function remember(string $key, Closure $fetch, int $ttl = self::ONE_MONTH, bool $cacheEmpty = true): ?array
    {
        $cached = $this->getCached($key);
        if ($cached !== null) {
            $decoded = $this->decode($cached);
            if ($decoded !== null) {
                return $decoded;
            }
            // Corrupted cache entry: fetch again, the entry is overwritten below.
        }

        $data = $fetch();
        if ($data !== null && ($cacheEmpty || $data !== [])) {
            $this->saveToCache($key, (string) json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $ttl);
        }

        return $data;
    }

    /**
     * @return array<mixed>|null null when $json is not a JSON array/object
     */
    private function decode(string $json): ?array
    {
        try {
            $decoded = json_decode($json, true, self::JSON_MAX_DEPTH, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * Proactive throttle before each request (0.5 s). Extracted as an overridable seam for tests.
     */
    protected function throttle(): void
    {
        if (!$this->isCliContext()) {
            return;
        }
        usleep(static::AUTH_THROTTLE_MICROSECONDS);
    }

    /**
     * Format author list into a semicolon-separated string.
     *
     * @param array<int, array<string, mixed>> $authorList
     */
    public function formatAuthors(array $authorList): string
    {
        if (empty($authorList)) {
            return '';
        }

        $parts = [];
        foreach ($authorList as $authorInfo) {
            $entry = (string) $authorInfo['raw_author_name'];
            if (isset($authorInfo['author']['orcid'])) {
                $entry .= ', ' . str_replace('https://orcid.org/', '', (string) $authorInfo['author']['orcid']);
            }
            $parts[] = $entry;
        }

        return implode('; ', $parts);
    }

    /**
     * Format first and last page into a "fp-lp" string.
     */
    public function formatPages(?string $fp, ?string $lp): string
    {
        if ($fp === null) {
            return '';
        }
        if ($lp === null || $fp === $lp) {
            return $fp;
        }
        return $fp . '-' . $lp;
    }

    /**
     * Resolve the best open-access info from OpenAlex location data.
     *
     * @param array<string, mixed>|null $primary
     * @param array<int, array<string, mixed>> $locations
     * @param array<string, mixed>|null $bestOa
     * @return array{source_title: string, oa_link: string}|string
     */
    public function resolveBestOaInfo(?array $primary, array $locations, ?array $bestOa): array|string
    {
        if ($bestOa !== null
            && isset($bestOa['source'])
            && is_array($bestOa['source'])
        ) {
            return [
                'source_title' => (string) ($bestOa['source']['display_name'] ?? ''),
                'oa_link'      => (string) ($bestOa['landing_page_url'] ?? ''),
            ];
        }

        if ($primary !== null
            && isset($primary['is_oa'])
            && $primary['is_oa'] === true
            && isset($primary['source'])
            && is_array($primary['source'])
        ) {
            return [
                'source_title' => (string) ($primary['source']['display_name'] ?? ''),
                'oa_link'      => (string) ($primary['landing_page_url'] ?? ''),
            ];
        }

        foreach ($locations as $location) {
            if (($location['is_oa'] ?? false) === true
                && isset($location['source'])
                && is_array($location['source'])
            ) {
                if ((string) ($location['source']['type'] ?? '') !== 'journal') {
                    $journal = $this->findJournalNameInLocations($locations);
                    if ($journal === '') {
                        $journal = (string) ($location['source']['display_name'] ?? '');
                    }
                } else {
                    $journal = (string) ($location['source']['display_name'] ?? '');
                }
                return ['source_title' => $journal, 'oa_link' => (string) ($location['landing_page_url'] ?? '')];
            }
        }

        return $this->findFirstAlternativeLocation($locations);
    }

    /**
     * Strip unwanted HAL display strings from a location name.
     */
    public function removeHalString(string $location): string
    {
        return in_array($location, self::UNWANTED_HAL_STRINGS, true) ? '' : $location;
    }

    /**
     * Find journal name by scanning locations array (O(n)).
     *
     * @param array<int, array<string, mixed>> $locations
     */
    private function findJournalNameInLocations(array $locations): string
    {
        foreach ($locations as $location) {
            if (!isset($location['source']) || !is_array($location['source'])) {
                continue;
            }
            if ((string) ($location['source']['type'] ?? '') === 'journal') {
                return (string) ($location['source']['display_name'] ?? '');
            }
            if ((string) ($location['version'] ?? '') === 'publishedVersion'
                && ($location['is_accepted'] ?? false) === true
                && ($location['is_published'] ?? false) === true
            ) {
                return (string) ($location['source']['display_name'] ?? '');
            }
        }
        return '';
    }

    /**
     * Find first location with a non-null source (fallback).
     *
     * @param array<int, array<string, mixed>> $locations
     * @return array{source_title: string, oa_link: string}|string
     */
    private function findFirstAlternativeLocation(array $locations): array|string
    {
        foreach ($locations as $location) {
            if (!isset($location['source']) || !is_array($location['source'])) {
                continue;
            }
            if ((string) ($location['source']['type'] ?? '') !== 'journal') {
                $journal = $this->findJournalNameInLocations($locations);
                if ($journal === '') {
                    $journal = (string) ($location['source']['display_name'] ?? '');
                }
            } else {
                $journal = (string) ($location['source']['display_name'] ?? '');
            }
            $oaLink = ($location['is_oa'] ?? false) === true
                ? (string) ($location['source']['landing_page_url'] ?? '')
                : '';
            return ['source_title' => $journal, 'oa_link' => $oaLink];
        }
        return '';
    }
}
