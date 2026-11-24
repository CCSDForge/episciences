<?php

declare(strict_types=1);

namespace Episciences\Tca\Exception;

/**
 * Turnitin refused the request with a 4xx status (other than 429): sending it again would get the same answer.
 * Never retried (spec §4.8).
 *
 * Subclasses identify the statuses a caller handles on its own: 404, 409 and 451.
 */
class RequestRejectedException extends TcaApiException
{
    #[\Override]
    public function isRetryable(): bool
    {
        return false;
    }
}
