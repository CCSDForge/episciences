<?php

declare(strict_types=1);

namespace Episciences\Tca\Http;

use Closure;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Guzzle middleware applying RetryPolicy to every Turnitin call.
 *
 * The client disables http_errors, so this middleware sees the 429 and 5xx responses themselves.
 * Before each new attempt the request body is rewound: the upload stream of PUT /original is read again from its
 * first byte (spec §2.1). A body that cannot be rewound is never sent twice: the second attempt would announce the
 * full Content-Length and send nothing. Every decision is logged; a chain that runs out of attempts is logged as a
 * WARNING with the submission id and the last HTTP status (spec §4.8).
 *
 * Reads the TcaOptions set by Client.
 */
final readonly class RetryMiddleware
{
    /** @var Closure(float): void */
    private Closure $sleep;

    /**
     * @param (Closure(float): void)|null $sleep waits the given number of seconds; replaced by tests
     */
    public function __construct(
        private RetryPolicy $policy,
        private LoggerInterface $logger,
        ?Closure $sleep = null
    ) {
        $this->sleep = $sleep ?? static function (float $seconds): void {
            usleep((int)round($seconds * 1_000_000));
        };
    }

    public function __invoke(callable $handler): Closure
    {
        return fn(RequestInterface $request, array $options): PromiseInterface => $this->attempt($handler, $request, $options, 1);
    }

    /**
     * @param array<string, mixed> $options
     */
    private function attempt(callable $handler, RequestInterface $request, array $options, int $attempt): PromiseInterface
    {
        $idempotent = TcaOptions::isIdempotent($options);

        /** @var PromiseInterface $promise */
        $promise = $handler($request, $options);

        return $promise->then(
            function (ResponseInterface $response) use ($handler, $request, $options, $attempt, $idempotent): ResponseInterface|PromiseInterface {
                $status = $response->getStatusCode();

                if (!$this->policy->isRetryableStatus($status, $idempotent) || !$this->canResend($request, $options, $attempt, $status, null)) {
                    return $response;
                }

                if ($this->policy->waitsBeyondMaxDelay($response)) {
                    $this->log('info', 'Turnitin asks to wait longer than the retry window: left to the queue retries', $options, $attempt, $status, null, [
                        'retry_after' => $response->getHeaderLine('Retry-After'),
                    ]);

                    return $response;
                }

                return $this->retry($handler, $request, $options, $attempt, $this->policy->delay($attempt, $response), $status, null);
            },
            function (mixed $reason) use ($handler, $request, $options, $attempt, $idempotent): PromiseInterface {
                if (
                    !$reason instanceof Throwable
                    || !$this->policy->isRetryableError($reason, $idempotent)
                    || !$this->canResend($request, $options, $attempt, null, $reason)
                ) {
                    return Create::rejectionFor($reason);
                }

                return $this->retry($handler, $request, $options, $attempt, $this->policy->delay($attempt), null, $reason);
            }
        );
    }

    /**
     * @param array<string, mixed> $options
     */
    private function canResend(RequestInterface $request, array $options, int $attempt, ?int $status, ?Throwable $error): bool
    {
        if (!$this->policy->canRetry($attempt)) {
            $this->log('warning', 'Turnitin call failed, no attempt left', $options, $attempt, $status, $error);
            return false;
        }

        if (!$request->getBody()->isSeekable()) {
            $this->log('warning', 'Turnitin call failed, not retried: the request body cannot be sent again', $options, $attempt, $status, $error);
            return false;
        }

        return true;
    }

    /**
     * @param array<string, mixed> $options
     */
    private function retry(
        callable $handler,
        RequestInterface $request,
        array $options,
        int $attempt,
        float $delay,
        ?int $status,
        ?Throwable $error
    ): PromiseInterface {
        $this->log('info', 'Turnitin call failed, retrying', $options, $attempt, $status, $error, ['delay_seconds' => round($delay, 1)]);

        ($this->sleep)($delay);
        $request->getBody()->rewind();

        return $this->attempt($handler, $request, $options, $attempt + 1);
    }

    /**
     * @param array<string, mixed> $options
     * @param array<string, mixed> $extra
     */
    private function log(string $level, string $message, array $options, int $attempt, ?int $status, ?Throwable $error, array $extra = []): void
    {
        $this->logger->log($level, $message, TcaOptions::logContext($options) + [
            'attempts' => $attempt,
            'max_attempts' => $this->policy->maxAttempts,
            'http_status' => $status,
            'error' => $error?->getMessage(),
        ] + $extra);
    }
}
