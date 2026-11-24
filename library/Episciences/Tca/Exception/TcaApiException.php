<?php

declare(strict_types=1);

namespace Episciences\Tca\Exception;

use RuntimeException;
use Throwable;

/**
 * Failure of a Turnitin Core API call, once the HTTP retries of the client are over.
 *
 * Callers branch on the subclass and on isRetryable(), never on the message: the body of a Turnitin error response
 * is an unstable debug message (spec §3.7). The message is meant for the logs and the console only.
 */
abstract class TcaApiException extends RuntimeException
{
    /**
     * @param string $endpoint endpoint template, e.g. "PUT /submissions/{id}/original"
     * @param int|null $httpStatus status of the last response, null when no response was received
     * @param string|null $submissionId Turnitin submission concerned, when there is one
     */
    public function __construct(
        string $message,
        public readonly string $endpoint,
        public readonly ?int $httpStatus = null,
        public readonly ?string $submissionId = null,
        ?Throwable $previous = null
    ) {
        parent::__construct($message, $httpStatus ?? 0, $previous);
    }

    /**
     * True when trying the same call again later may succeed: the message is then retried by Messenger (spec §4.8).
     */
    /** Whether the same call may succeed later; final by default. */
    public function isRetryable(): bool
    {
        return false;
    }
}
