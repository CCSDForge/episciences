<?php

declare(strict_types=1);

namespace Episciences\Tca\Exception;

/**
 * Turnitin answered with a success status but an unusable body: invalid JSON, or a mandatory structural field
 * (such as the submission id) is missing. Unknown fields and unknown enum values never cause it (spec §3.7).
 *
 * Not retried: the same call is expected to return the same body.
 */
final class InvalidResponseException extends TcaApiException
{
    #[\Override]
    public function isRetryable(): bool
    {
        return false;
    }
}
