<?php
declare(strict_types=1);

namespace Episciences\Api;

use Episciences_DoiTools;
use JsonException;
use Psr\Cache\InvalidArgumentException;

/**
 * OpenCitations REST API v2 client.
 *
 * Cache namespace : enrichmentCitations
 * Cache key      : sha1(Episciences_DoiTools::toKey($doi)) . '_citations.json'
 *
 */
class OpenCitationsApiClient extends AbstractApiClient
{
    private const CACHE_KEY_SUFFIX = '_citations.json';
    private const CITATIONS_PREFIX = 'coci => ';

    /**
     * Fetch DOIs that cite the given DOI from OpenCitations (API v2).
     *
     * Returns:
     *  - null  : API error (response not cached)
     *  - []    : API returned 0 citations (cached correctly)
     *  - array : list of citation rows from the API
     *
     * @return array<int, array<string, string>>|null
     * @throws InvalidArgumentException
     */
    public function fetchCitingDois(string $doi): ?array
    {
        $trimDoi = Episciences_DoiTools::normalize($doi);
        $key = sha1(Episciences_DoiTools::toKey($doi)) . self::CACHE_KEY_SUFFIX;

        $cached = $this->getCached($key);
        if ($cached !== null) {
            $decodedCache = $this->decodeRows($cached, $trimDoi);
            if ($decodedCache !== null) {
                $this->logger->info('OpenCitations data from cache for DOI ' . $trimDoi);
                return $decodedCache;
            }
            // Corrupted cache entry: ignore it and query the API again (the entry is overwritten below)
        }

        $this->logger->info('Fetching OpenCitations data for DOI ' . $trimDoi);

        // OpenCitations v2 requires the ID parameter to have a scheme prefix (e.g. "doi:10.xxx/yyy")
        // The DOI is percent-encoded (it may contain "#", "?", "%"...) but its "/" separators are kept readable.
        $apiId = 'doi:' . str_replace('%2F', '/', rawurlencode($trimDoi));

        if (str_contains(OPENCITATIONS_APIURL, '/v1/')) {
            $this->logger->warning('OPENCITATIONS.APIURL still points to the OpenCitations API v1: update config/pwd.json to the v2 URL (see config/dist-pwd.json)');
        }

        $headers = $this->defaultHeaders();
        if (defined('OPENCITATIONS_TOKEN') && (string) constant('OPENCITATIONS_TOKEN') !== '') {
            $headers['authorization'] = constant('OPENCITATIONS_TOKEN');
        }

        // Rate limit: 180 req/min per IP. Throttled before every attempt.
        $body = $this->getWithRetry(OPENCITATIONS_APIURL . $apiId, $headers, 'OpenCitations', 'DOI ' . $trimDoi, new HttpRetryPolicy(
            delayPerAttempt: 2,
            beforeEachAttempt: fn () => $this->throttle(),
        ));

        if ($body === null) {
            return null;
        }

        $decoded = $this->decodeRows($body, $trimDoi);
        if ($decoded === null) {
            return null;
        }

        $this->saveToCache($key, $body);
        $this->logger->info('OpenCitations data cached for DOI ' . $trimDoi);

        return $decoded;
    }

    /**
     * Decode a JSON body into a list of citation rows.
     * Returns null (and logs) when the body is not valid JSON or not a JSON array/object.
     *
     * @return array<int, array<string, string>>|null
     */
    private function decodeRows(string $body, string $doi): ?array
    {
        try {
            $decoded = json_decode($body, true, self::JSON_MAX_DEPTH, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            $this->logger->error('OpenCitations API error decoding JSON for DOI ' . $doi . ': ' . $e->getMessage());
            return null;
        }

        if (!is_array($decoded)) {
            $this->logger->error('OpenCitations API unexpected JSON payload (not an array) for DOI ' . $doi);
            return null;
        }

        return $decoded;
    }

    /**
     * Proactive throttle before each request to respect the OpenCitations rate limit
     * (180 req/min per IP, ~3 req/s). Extracted as an overridable seam for tests.
     */
    protected function throttle(): void
    {
        if (!$this->isCliContext()) {
            return;
        }
        usleep(static::AUTH_THROTTLE_MICROSECONDS);
    }

    /**
     * Extract clean DOI strings from OpenCitations citation rows.
     *
     * @param array<int, array<string, string>> $rows raw rows from the OpenCitations API
     * @return array<string> list of clean DOIs (empty string if no DOI found in a row)
     */
    public function extractCitingDois(array $rows): array
    {
        return array_map(function (array $row): string {
            $raw = trim(str_replace(self::CITATIONS_PREFIX, '', $row['citing'] ?? ''));

            if ($raw === '') {
                return '';
            }

            // Format A: space-separated identifiers with "doi:" prefix
            // e.g. "doi:10.xxx/yyy pmid:12345678"
            foreach (explode(' ', $raw) as $id) {
                if (str_starts_with($id, 'doi:')) {
                    $doi = substr($id, 4);
                    return (string) preg_replace('/;.*$/', '', $doi);
                }
            }

            // Format B: plain DOI with no prefix (legacy API v1 format, may still be in cache)
            // e.g. "10.4000/lisa.8913"
            if (str_starts_with($raw, '10.')) {
                return (string) preg_replace('/;.*$/', '', $raw);
            }

            $this->logger->info('OpenCitations citing row without DOI ignored: ' . $raw);

            return '';
        }, $rows);
    }
}
