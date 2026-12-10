<?php
declare(strict_types=1);

namespace Episciences\Api;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\BadResponseException;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Exception\RequestException;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Cache\InvalidArgumentException;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\LoggerInterface;

/**
 * Base class for all Episciences API clients.
 *
 * Provides shared caching helpers, default HTTP headers, JSON constants, and the
 * common OpenAIRE-AAI HTTP request logic (bi-mode auth, adaptive throttling,
 * 401/429 retry) reused by every client that talks to a graph.openaire.eu endpoint.
 * Concrete subclasses must inject a Guzzle Client and a PSR-6 cache pool
 * (either real FilesystemAdapter or ArrayAdapter for tests).
 */
abstract class AbstractApiClient
{
    public const ONE_MONTH = 3600 * 24 * 31;
    public const ONE_WEEK = 3600 * 24 * 7;
    protected const JSON_MAX_DEPTH = 512;

    // Rate limits per https://graph.openaire.eu/docs/apis/terms#authentication--limits
    protected const AUTH_THROTTLE_MICROSECONDS = 500000; // 500ms (~2 req/s, quota 7200 req/h, authenticated)
    protected const UNAUTH_THROTTLE_SECONDS    = 60;      // 60s (1 req/min, quota 60 req/h, anonymous)
    protected const MAX_RETRIES = 3;

    protected Client $client;
    protected CacheItemPoolInterface $cache;
    protected LoggerInterface $logger;
    protected ?OpenAireTokenProvider $tokenProvider = null;

    public function __construct(Client $client, CacheItemPoolInterface $cache, LoggerInterface $logger)
    {
        $this->client = $client;
        $this->cache = $cache;
        $this->logger = $logger;
    }

    /**
     * True when a token provider is set up with client credentials (authenticated mode).
     */
    public function isAuthenticated(): bool
    {
        return $this->tokenProvider?->isConfigured() ?? false;
    }

    // -------------------------------------------------------------------------
    // HTTP request with bi-mode auth, adaptive throttling, and 401/429 retry
    // -------------------------------------------------------------------------

    /**
     * Issue the GET request, handling authentication, throttling, and 401/429 retry.
     * Returns the raw response body, or null on unrecoverable error / exhausted retries.
     *
     * $serviceLabel is used only to prefix log messages (e.g. "OpenAIRE", "Scholexplorer").
     */
    protected function requestWithRetry(string $url, int $paperId, string $serviceLabel): ?string
    {
        $token          = $this->tokenProvider?->getAccessToken();
        $headers        = $this->defaultHeaders();
        $minDelay       = 0;
        $onUnauthorized = null;

        if ($token !== null) {
            $headers['Authorization'] = 'Bearer ' . $token;
            $this->throttleAuthenticated();
            // 401 Unauthorized: token revoked/expired -> refresh it and retry once.
            $onUnauthorized = fn (): ?array => $this->refreshTokenHeaders($headers, $serviceLabel);
        } else {
            $this->logger->warning(
                "{$serviceLabel} unauthenticated mode active: throttling for " . static::UNAUTH_THROTTLE_SECONDS . 's (rate limit: 60 req/h)'
            );
            $this->throttleUnauthenticated();
            $minDelay = static::UNAUTH_THROTTLE_SECONDS;
        }

        return $this->getWithRetry($url, $headers, $serviceLabel, "paper {$paperId}", new HttpRetryPolicy(
            delayPerAttempt: 3,
            minDelay: $minDelay,
            onUnauthorized: $onUnauthorized,
            requestOptions: [
                'allow_redirects' => [
                    'max'       => 2,
                    'strict'    => true,
                    'referer'   => true,
                    'protocols' => ['https'],
                ],
                'verify'          => true,
            ],
        ));
    }

    /**
     * Clear the cached OpenAIRE token and return the headers with a fresh one,
     * or null when no new token can be obtained.
     *
     * @param array<string, string> $headers
     * @return array<string, string>|null
     */
    private function refreshTokenHeaders(array $headers, string $serviceLabel): ?array
    {
        if ($this->tokenProvider === null) {
            return null;
        }

        $this->logger->warning("{$serviceLabel} 401 Unauthorized received, refreshing token...");
        $this->tokenProvider->clearTokenCache();
        $token = $this->tokenProvider->getAccessToken();
        if ($token === null) {
            return null;
        }

        $headers['Authorization'] = 'Bearer ' . $token;
        return $headers;
    }

    /**
     * GET $url with up to MAX_RETRIES attempts: 429 back-off (CLI only), optional 401 handling.
     * Returns the raw response body, or null on unrecoverable error / exhausted retries.
     *
     * $context is the subject of the log lines (e.g. "paper 123", "DOI 10.x/y").
     * The URL and the Guzzle exception message are never logged: the URL may carry an API key.
     *
     * @param array<string, string> $headers
     */
    protected function getWithRetry(
        string $url,
        array $headers,
        string $serviceLabel,
        string $context,
        HttpRetryPolicy $policy = new HttpRetryPolicy()
    ): ?string {
        $options          = ['timeout' => 30] + $policy->requestOptions;
        $unauthorizedDone = false;

        for ($attempt = 1; $attempt <= static::MAX_RETRIES; $attempt++) {
            if ($policy->beforeEachAttempt !== null) {
                ($policy->beforeEachAttempt)();
            }

            try {
                $response = $this->client->get($url, ['headers' => $headers] + $options);
                $this->logRateLimitStatus($response, $serviceLabel);
                return $response->getBody()->getContents();
            } catch (ClientException $e) {
                $next = $this->handleClientException($e, $attempt, $headers, $serviceLabel, $context, $policy, $unauthorizedDone);
                if (!is_array($next)) {
                    return $next;
                }
                $headers = $next;
            } catch (BadResponseException $e) {
                $this->logger->error("{$serviceLabel} API error for {$context} (HTTP {$e->getResponse()->getStatusCode()})");
                return null;
            } catch (GuzzleException $e) {
                $this->logger->error("{$serviceLabel} API connection error for {$context}: " . self::describeTransferError($e));
                return null;
            }
        }

        return null;
    }

    /**
     * Cause of a connection error without the request URL, which may carry an API key:
     * "GuzzleHttp\Exception\ConnectException (cURL 28: Operation timed out after 30001 milliseconds)".
     */
    private static function describeTransferError(GuzzleException $e): string
    {
        $context = $e instanceof ConnectException || $e instanceof RequestException ? $e->getHandlerContext() : [];
        $errno   = $context['errno'] ?? null;
        $error   = $context['error'] ?? null;
        if (!is_int($errno) || !is_string($error)) {
            return $e::class;
        }

        // cURL messages name the host at most; strip any URL all the same.
        $error = (string) preg_replace('~\S+://\S+~', '<url>', $error);

        return sprintf('%s (cURL %d: %s)', $e::class, $errno, $error);
    }

    /**
     * Decide what to do after a 4xx response.
     *
     * @param array<string, string> $headers
     * @param bool $unauthorizedDone set to true once the 401 handler has run (it runs at most once)
     * @return array<string, string>|string|null headers to retry with, final body ('' for a 404
     *         when the policy allows it), or null to give up
     */
    private function handleClientException(
        ClientException $e,
        int $attempt,
        array $headers,
        string $serviceLabel,
        string $context,
        HttpRetryPolicy $policy,
        bool &$unauthorizedDone
    ): array|string|null {
        $statusCode = $e->getResponse()->getStatusCode();

        if ($statusCode === 404 && $policy->notFoundAsEmpty) {
            return '';
        }

        // Gated on a dedicated flag (not the attempt counter) so a 401 occurring after
        // a prior 429 backoff still gets its single retry.
        if ($statusCode === 401 && $policy->onUnauthorized !== null && !$unauthorizedDone) {
            $unauthorizedDone = true;
            $newHeaders = ($policy->onUnauthorized)();
            if ($newHeaders !== null) {
                return $newHeaders;
            }
        }

        if ($statusCode !== 429) {
            $this->logger->error("{$serviceLabel} API error for {$context} (HTTP {$statusCode})");
            return null;
        }

        return $this->waitBeforeRetry($e, $attempt, $serviceLabel, $context, $policy) ? $headers : null;
    }

    /**
     * 429 Too Many Requests: wait before the next attempt.
     * Returns false (no retry) outside CLI execution or when the attempts are exhausted.
     */
    private function waitBeforeRetry(
        ClientException $e,
        int $attempt,
        string $serviceLabel,
        string $context,
        HttpRetryPolicy $policy
    ): bool {
        // Never block the request thread outside CLI execution (e.g. a request
        // triggered synchronously from a controller action).
        if (!$this->isCliContext()) {
            $this->logger->warning(
                "{$serviceLabel} 429 Too Many Requests for {$context}; not retrying outside CLI execution (would block the request)"
            );
            return false;
        }

        if ($attempt >= static::MAX_RETRIES) {
            $this->logger->critical(
                "{$serviceLabel} API: rate limit (429) exhausted after {$attempt} attempts for {$context}, giving up"
            );
            return false;
        }

        $sleepSeconds = $policy->retryDelay($attempt, (int) $e->getResponse()->getHeaderLine('Retry-After'));
        $this->logger->warning(
            "{$serviceLabel} 429 Too Many Requests for {$context} (attempt {$attempt}/" . static::MAX_RETRIES . "). Waiting {$sleepSeconds}s..."
        );
        $this->backoff($sleepSeconds);
        return true;
    }

    /**
     * Log rate-limit response headers (x-ratelimit-used / x-ratelimit-limit), if present.
     */
    protected function logRateLimitStatus(ResponseInterface $response, string $serviceLabel): void
    {
        $used  = $response->getHeaderLine('x-ratelimit-used');
        $limit = $response->getHeaderLine('x-ratelimit-limit');
        if ($used === '' || $limit === '') {
            return;
        }

        $this->logger->debug("{$serviceLabel} Rate Limit status: {$used}/{$limit}");
        if ((int) $limit > 0 && (int) $used > ((int) $limit * 0.85)) {
            $this->logger->warning("{$serviceLabel} Rate Limit threshold > 85%: {$used}/{$limit}");
        }
    }

    /**
     * Proactive throttle before an authenticated request (~2 req/s, quota 7200 req/h).
     * Extracted as an overridable seam so tests can skip the real delay.
     */
    protected function throttleAuthenticated(): void
    {
        if (!$this->isCliContext()) {
            $this->logger->debug('authenticated throttle skipped outside CLI execution');
            return;
        }
        usleep(static::AUTH_THROTTLE_MICROSECONDS);
    }

    /**
     * Proactive throttle before an anonymous request (1 req/min, quota 60 req/h).
     * Extracted as an overridable seam so tests can skip the real delay.
     */
    protected function throttleUnauthenticated(): void
    {
        if (!$this->isCliContext()) {
            $this->logger->debug('unauthenticated throttle skipped outside CLI execution');
            return;
        }
        sleep(static::UNAUTH_THROTTLE_SECONDS);
    }

    /**
     * Reactive backoff wait after an HTTP 429 response.
     * Extracted as an overridable seam so tests can skip the real delay.
     */
    protected function backoff(int $seconds): void
    {
        sleep($seconds);
    }

    /**
     * True when running under the CLI SAPI (batch commands), false for an HTTP request.
     * Extracted as an overridable seam so tests can simulate the HTTP path.
     */
    protected function isCliContext(): bool
    {
        return PHP_SAPI === 'cli';
    }

    /**
     * Default HTTP headers shared by all API clients.
     *
     * @return array<string, string>
     */
    protected function defaultHeaders(): array
    {
        return [
            'User-Agent'   => EPISCIENCES_USER_AGENT,
            'Content-Type' => 'application/json',
            'Accept'       => 'application/json',
        ];
    }

    /**
     * Return cached string value for key, or null on cache miss.
     *
     * @throws InvalidArgumentException
     */
    protected function getCached(string $key): ?string
    {
        $item = $this->cache->getItem($key);
        if ($item->isHit()) {
            return (string) $item->get();
        }
        return null;
    }

    /**
     * Store a string value in cache, for ONE_MONTH by default.
     *
     * @throws InvalidArgumentException
     */
    protected function saveToCache(string $key, string $data, int $ttl = self::ONE_MONTH): void
    {
        $item = $this->cache->getItem($key);
        $item->set($data);
        $item->expiresAfter($ttl);
        $this->cache->save($item);
    }
}
