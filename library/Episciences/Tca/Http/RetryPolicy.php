<?php

declare(strict_types=1);

namespace Episciences\Tca\Http;

use Closure;
use DateTimeImmutable;
use Exception;
use GuzzleHttp\Exception\ConnectException;
use Psr\Http\Message\ResponseInterface;
use Throwable;

/**
 * Retry rules of the Turnitin calls (spec §4.8), shared by the HTTP retries of RetryMiddleware and by the
 * classification of the final errors in Client, so that both always agree.
 *
 * Retried: transport errors, 429 and 5xx, with an exponential backoff (10 s, doubled each time, capped at 10 min),
 * jittered upwards; a Retry-After header wins over the computed delay. At most 5 attempts per call.
 * Never retried: any other 4xx, the caller gets a final error.
 *
 * Calls that are not idempotent (POST /submissions creates a billable submission, POST /webhooks a webhook) are only
 * retried when Turnitin surely did not process the first attempt: the connection could not be opened (DNS, TCP, TLS),
 * or the answer was 429 or 503 (request refused before processing). After a timeout or another 5xx, Turnitin may have
 * created the submission anyway: retrying would create and bill a second one. This is stricter than the "5xx retried"
 * of spec §4.8, on purpose.
 */
final readonly class RetryPolicy
{
    public const int MAX_ATTEMPTS = 5;
    public const float INITIAL_DELAY = 10.0;
    public const float MAX_DELAY = 600.0;
    /** Upper part of the jitter: a delay of 10 s becomes 10 to 12.5 s. */
    public const float JITTER_RATIO = 0.25;

    /**
     * cURL errors raised before the request was sent.
     * 6 could not resolve host, 7 could not connect, 35 TLS handshake failed.
     */
    private const array NOT_SENT_CURL_ERRORS = [6, 7, 35];

    /** Statuses meaning the request was refused before being processed. */
    private const array NOT_PROCESSED_STATUSES = [429, 503];

    /** @var Closure(): float random number in [0, 1) */
    private Closure $random;

    /**
     * @param (Closure(): float)|null $random source of the jitter, replaced by tests
     */
    public function __construct(
        public int $maxAttempts = self::MAX_ATTEMPTS,
        public float $initialDelay = self::INITIAL_DELAY,
        public float $maxDelay = self::MAX_DELAY,
        ?Closure $random = null
    ) {
        $this->random = $random ?? static fn(): float => mt_rand() / (mt_getrandmax() + 1);
    }

    /** Throttling or server error: the same call may succeed later. */
    public static function isTransientStatus(int $status): bool
    {
        return $status === 429 || ($status >= 500 && $status <= 599);
    }

    /** The request was surely not processed: even a non-idempotent call can be sent again. */
    public static function isNotProcessedStatus(int $status): bool
    {
        return in_array($status, self::NOT_PROCESSED_STATUSES, true);
    }

    /** The connection failed before the request was sent. */
    public static function wasNotSent(Throwable $error): bool
    {
        return $error instanceof ConnectException
            && in_array($error->getHandlerContext()['errno'] ?? null, self::NOT_SENT_CURL_ERRORS, true);
    }

    public function canRetry(int $attempt): bool
    {
        return $attempt < $this->maxAttempts;
    }

    public function isRetryableStatus(int $status, bool $idempotent): bool
    {
        return $idempotent ? self::isTransientStatus($status) : self::isNotProcessedStatus($status);
    }

    /**
     * Transport errors: no response was received.
     */
    public function isRetryableError(Throwable $error, bool $idempotent): bool
    {
        return $idempotent || self::wasNotSent($error);
    }

    /**
     * Turnitin asks to wait longer than this process waits between two attempts (maintenance window): retrying sooner
     * would fail again. The call is not retried here; the caller's error is transient, and the Messenger retries,
     * spread over 8 hours, take over.
     */
    public function waitsBeyondMaxDelay(ResponseInterface $response, ?DateTimeImmutable $now = null): bool
    {
        return ($this->retryAfter($response, $now ?? new DateTimeImmutable()) ?? 0.0) > $this->maxDelay;
    }

    /**
     * Seconds to wait before the next attempt: Retry-After when Turnitin sends it (spec §4.8: it wins; see
     * waitsBeyondMaxDelay() above 10 min), otherwise 10 s × 2^(attempt-1), plus up to 25 % of random jitter so that
     * workers retrying together do not hit Turnitin at the same second, capped at 10 min.
     *
     * @param int $attempt number of the attempt that just failed, from 1
     */
    public function delay(int $attempt, ?ResponseInterface $response = null, ?DateTimeImmutable $now = null): float
    {
        $retryAfter = $response instanceof ResponseInterface ? $this->retryAfter($response, $now ?? new DateTimeImmutable()) : null;

        if ($retryAfter !== null) {
            return min($retryAfter, $this->maxDelay);
        }

        $base = $this->initialDelay * (2 ** max(0, $attempt - 1));

        return min($base * (1 + self::JITTER_RATIO * ($this->random)()), $this->maxDelay);
    }

    /**
     * Retry-After as delay-seconds or as an HTTP date; null when absent or invalid.
     */
    public function retryAfter(ResponseInterface $response, DateTimeImmutable $now): ?float
    {
        $value = trim($response->getHeaderLine('Retry-After'));

        if ($value === '') {
            return null;
        }

        if (ctype_digit($value)) {
            return (float)$value;
        }

        try {
            $date = new DateTimeImmutable($value);
        } catch (Exception) {
            return null;
        }

        return max(0.0, (float)($date->getTimestamp() - $now->getTimestamp()));
    }
}
