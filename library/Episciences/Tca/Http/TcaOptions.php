<?php

declare(strict_types=1);

namespace Episciences\Tca\Http;

/**
 * Custom Guzzle request options set by Client and read by the TCA middlewares.
 */
final class TcaOptions
{
    /** Endpoint template for the logs and the exceptions, e.g. "PUT /submissions/{id}/original". */
    public const string ENDPOINT = 'tca_endpoint';
    /** Turnitin submission concerned by the call, if any. */
    public const string SUBMISSION_ID = 'tca_submission_id';
    /** False for the calls that must not be repeated blindly (see RetryPolicy). */
    public const string IDEMPOTENT = 'tca_idempotent';

    private function __construct()
    {
    }

    /** @param array<string, mixed> $options */
    public static function isIdempotent(array $options): bool
    {
        return ($options[self::IDEMPOTENT] ?? true) !== false;
    }

    /**
     * Context shared by every log line about a call.
     *
     * @param array<string, mixed> $options
     * @return array{endpoint: mixed, submission_id: mixed}
     */
    public static function logContext(array $options): array
    {
        return [
            'endpoint' => $options[self::ENDPOINT] ?? null,
            'submission_id' => $options[self::SUBMISSION_ID] ?? null,
        ];
    }
}
