<?php
declare(strict_types=1);

namespace Episciences\Api;

use Closure;

/**
 * Per-client settings of AbstractApiClient::getWithRetry().
 *
 * The delay after an HTTP 429 is max($minDelay, Retry-After when set, otherwise $attempt * $delayPerAttempt).
 */
final readonly class HttpRetryPolicy
{
    /**
     * @param Closure(): void|null $beforeEachAttempt called before every attempt (proactive throttle)
     * @param Closure(): (array<string, string>|null)|null $onUnauthorized called once on a 401:
     *        returns the new headers to retry with, or null to give up
     * @param bool $notFoundAsEmpty a 404 returns '' instead of null
     * @param array<string, mixed> $requestOptions extra Guzzle request options
     */
    public function __construct(
        public int $delayPerAttempt = 2,
        public int $minDelay = 0,
        public ?Closure $beforeEachAttempt = null,
        public ?Closure $onUnauthorized = null,
        public bool $notFoundAsEmpty = false,
        public array $requestOptions = [],
    ) {
    }

    public function retryDelay(int $attempt, int $retryAfter): int
    {
        return max($this->minDelay, $retryAfter > 0 ? $retryAfter : $attempt * $this->delayPerAttempt);
    }
}
