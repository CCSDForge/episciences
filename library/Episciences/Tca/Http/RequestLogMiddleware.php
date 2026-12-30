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
 * Logs every HTTP attempt to Turnitin (spec §4.10, certification questions 5 to 10): endpoint, method, HTTP status,
 * X-Turnitin-* response headers, elapsed time and submission id.
 *
 * Placed inside RetryMiddleware, so each attempt of a retried call gets its own line.
 * Bodies are never logged here: the response of viewer-url holds a bearer token, and file uploads are binary.
 */
final readonly class RequestLogMiddleware
{
    private const string TURNITIN_HEADER_PREFIX = 'x-turnitin-';

    /** Longest part of an error body copied to the logs, for debugging only. */
    private const int ERROR_BODY_MAX_LENGTH = 300;

    public function __construct(private LoggerInterface $logger)
    {
    }

    public function __invoke(callable $handler): Closure
    {
        return function (RequestInterface $request, array $options) use ($handler): PromiseInterface {
            $start = hrtime(true);

            /** @var PromiseInterface $promise */
            $promise = $handler($request, $options);

            return $promise->then(
                function (ResponseInterface $response) use ($request, $options, $start): ResponseInterface {
                    $context = $this->context($request, $options, $start) + [
                        'http_status' => $response->getStatusCode(),
                        'turnitin_headers' => $this->turnitinHeaders($response),
                    ];

                    if ($response->getStatusCode() >= 400) {
                        // A debug message: logged (and redacted by the logger), never parsed nor put in an exception
                        $this->logger->warning('Turnitin call', $context + ['error_body' => $this->errorExcerpt($response)]);
                    } else {
                        $this->logger->info('Turnitin call', $context);
                    }

                    return $response;
                },
                function (mixed $reason) use ($request, $options, $start): PromiseInterface {
                    $this->logger->warning('Turnitin call failed without response', $this->context($request, $options, $start) + [
                        'error' => $reason instanceof Throwable ? $reason->getMessage() : get_debug_type($reason),
                    ]);

                    return Create::rejectionFor($reason);
                }
            );
        };
    }

    /**
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    private function context(RequestInterface $request, array $options, int|float $start): array
    {
        return TcaOptions::logContext($options) + [
            'method' => $request->getMethod(),
            'api_path' => $request->getUri()->getPath(),
            'duration_ms' => (int)round((hrtime(true) - $start) / 1_000_000),
        ];
    }

    /** The start of an error body, on one line; the body is left readable for the caller. */
    private function errorExcerpt(ResponseInterface $response): string
    {
        $body = $response->getBody();

        if (!$body->isSeekable()) {
            return '';
        }

        $body->rewind();
        $excerpt = mb_strcut($body->read(self::ERROR_BODY_MAX_LENGTH * 2), 0, self::ERROR_BODY_MAX_LENGTH, 'UTF-8');
        $body->rewind();

        return trim(preg_replace('/\s+/', ' ', $excerpt) ?? '');
    }

    /** @return array<string, string> */
    private function turnitinHeaders(ResponseInterface $response): array
    {
        $headers = [];

        foreach ($response->getHeaders() as $name => $values) {
            if (str_starts_with(strtolower((string)$name), self::TURNITIN_HEADER_PREFIX)) {
                $headers[(string)$name] = implode(', ', $values);
            }
        }

        return $headers;
    }
}
