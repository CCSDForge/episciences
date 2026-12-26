<?php
declare(strict_types=1);

namespace Episciences\Api;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Exception\GuzzleException;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;

/**
 * Client for the Episciences bibliographic reference extraction API.
 *
 * Fetches and parses structured citations by submitting a PDF URL
 * to the configured biblioref service endpoint.
 *
 * Security note: the PDF URL is validated (HTTP/HTTPS only) and URL-encoded
 * before being passed as a query parameter, preventing SSRF via non-HTTP schemes.
 */
class BiblioRefApiClient extends AbstractApiClient
{
    private const ENDPOINT = '/visualize-citations';

    /** Seconds, connection included: a stuck API must not block a worker or a page. */
    private const TIMEOUT = 10;

    /**
     * Client errors that say nothing about the references of the paper: access refused (configuration),
     * timeout, too many requests. The others (e.g. 400) are final: the same request would fail again.
     */
    private const array INCONCLUSIVE_CLIENT_ERRORS = [401, 403, 408, 429];

    private string $baseUrl;
    private bool $sslVerify;

    public function __construct(
        Client $client,
        CacheItemPoolInterface $cache,
        LoggerInterface $logger,
        string $baseUrl = '',
        bool $sslVerify = true
    ) {
        parent::__construct($client, $cache, $logger);
        $this->baseUrl = $baseUrl;
        $this->sslVerify = $sslVerify;
    }

    /**
     * Fetch bibliographic references for a given PDF URL.
     *
     * The PDF URL is validated (HTTP/HTTPS only) before use.
     * Returns an empty array on invalid URL, missing configuration,
     * HTTP failure, or unexpected API response format.
     *
     * @return array<int, array<string, mixed>>
     */
    public function fetchBibRef(string $pdfUrl): array
    {
        try {
            return $this->fetchBibRefOrFail($pdfUrl);
        } catch (BiblioRefUnavailableException) {
            return []; // already logged
        }
    }

    /**
     * Same as fetchBibRef(), but a failure (timeout, connection error, HTTP 5xx, access refused, unreadable
     * answer) is not mistaken for a paper without references.
     * For such a paper, the API answers HTTP 200 with {"status": 200, "message": "No reference found"}.
     *
     * @return array<int, array<string, mixed>>
     * @throws BiblioRefUnavailableException
     */
    public function fetchBibRefOrFail(string $pdfUrl): array
    {
        if (!$this->isValidHttpUrl($pdfUrl)) {
            $this->logger->warning(sprintf('BiblioRef: rejected non-HTTP URL "%s"', $pdfUrl));
            return [];
        }

        if ($this->baseUrl === '') {
            $this->logger->warning('BiblioRef: base URL is not configured');
            return [];
        }

        $apiUrl = $this->baseUrl . self::ENDPOINT . '?url=' . rawurlencode($pdfUrl);

        try {
            $body = $this->client->get($apiUrl, ['verify' => $this->sslVerify, 'timeout' => self::TIMEOUT])->getBody()->getContents();
        } catch (GuzzleException $e) {
            $this->logger->error(sprintf(
                'BiblioRef API error for PDF "%s" — code %s: %s',
                $pdfUrl,
                $e->getCode(),
                $e->getMessage()
            ));
            if ($e instanceof ClientException && !in_array($e->getCode(), self::INCONCLUSIVE_CLIENT_ERRORS, true)) {
                return [];
            }
            throw new BiblioRefUnavailableException($e->getMessage(), 0, $e);
        }

        if (!is_array(json_decode($body, true))) {
            $message = sprintf('BiblioRef: unreadable answer for PDF "%s"', $pdfUrl);
            $this->logger->error($message);
            throw new BiblioRefUnavailableException($message);
        }

        return $this->parseResponse($body);
    }

    /**
     * Parse a raw JSON string from the biblioref API into a structured citation array.
     *
     * The API returns either:
     *   - A list of citation objects (success path)
     *   - An object with a top-level "message" key (API-level error indicator)
     *
     * Each output entry may contain:
     *   - 'unstructured_citation': raw text of the reference (from 'raw_reference')
     *   - 'doi': DOI string
     *   - 'csl': CSL-JSON representation
     *
     * Citations with a missing or unparseable 'ref' field are silently skipped.
     *
     * @return array<int, array<string, mixed>>
     */
    public function parseResponse(string $rawJson): array
    {
        try {
            $decoded = json_decode($rawJson, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            $this->logger->warning(sprintf('BiblioRef: failed to decode API response: %s', $e->getMessage()));
            return [];
        }

        if (!is_array($decoded) || array_key_exists('message', $decoded)) {
            return [];
        }

        // A missing/non-numeric referenceOrder sorts last (PHP_INT_MAX sentinel); mirrored in
        // public/js/paper/biblioRef.js (BiblioRefParser.parseCitation + the citations.sort comparator).
        uasort($decoded, static function ($a, $b): int {
            $orderA = is_array($a) && isset($a['referenceOrder']) && is_numeric($a['referenceOrder']) ? (int) $a['referenceOrder'] : PHP_INT_MAX;
            $orderB = is_array($b) && isset($b['referenceOrder']) && is_numeric($b['referenceOrder']) ? (int) $b['referenceOrder'] : PHP_INT_MAX;
            return $orderA <=> $orderB;
        });

        $result = [];
        foreach ($decoded as $citation) {
            if (!is_array($citation) || !isset($citation['ref'])) {
                continue;
            }

            // Handle both old API (ref is a JSON-encoded string) and new API (ref is already decoded)
            if (is_string($citation['ref'])) {
                try {
                    $reference = json_decode($citation['ref'], true, 512, JSON_THROW_ON_ERROR);
                } catch (\JsonException $e) {
                    $this->logger->warning(sprintf('BiblioRef: skipping citation with invalid ref JSON: %s', $e->getMessage()));
                    continue;
                }
                if (!is_array($reference)) {
                    continue;
                }
            } elseif (is_array($citation['ref'])) {
                $reference = $citation['ref'];
            } else {
                continue;
            }

            $entry = [];

            if (isset($reference['raw_reference']) && is_string($reference['raw_reference'])) {
                $entry['unstructured_citation'] = $reference['raw_reference'];
            }

            if (isset($reference['doi']) && is_string($reference['doi'])) {
                $entry['doi'] = $reference['doi'];
            }

            // Handle both old API (csl is a JSON-encoded string) and new API (csl is already decoded)
            if (isset($citation['csl'])) {
                if (is_string($citation['csl'])) {
                    try {
                        $csl = json_decode($citation['csl'], true, 512, JSON_THROW_ON_ERROR);
                    } catch (\JsonException $e) {
                        $this->logger->warning(sprintf('BiblioRef: skipping citation with invalid csl JSON: %s', $e->getMessage()));
                        $csl = null;
                    }
                } elseif (is_array($citation['csl'])) {
                    $csl = $citation['csl'];
                } else {
                    $csl = null;
                }

                if (is_array($csl)) {
                    $entry['csl'] = $csl;
                }
            }

            $result[] = $entry;
        }

        return $result;
    }

    /**
     * Return true only if the URL has a valid HTTP or HTTPS scheme.
     *
     * Prevents SSRF via file://, ftp://, gopher://, etc.
     */
    private function isValidHttpUrl(string $url): bool
    {
        if (filter_var($url, FILTER_VALIDATE_URL) === false) {
            return false;
        }

        $scheme = parse_url($url, PHP_URL_SCHEME);
        return is_string($scheme) && ($scheme === 'http' || $scheme === 'https');
    }
}
