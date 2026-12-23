<?php

declare(strict_types=1);

namespace Episciences\Tca\Exception;

/**
 * Turnitin unreachable, throttling (429) or server error (5xx) after the HTTP retries of the client:
 * the message is retried later at the Messenger level, within the 8-hour window of spec §4.8.
 */
final class TransientApiException extends TcaApiException
{
    #[\Override]
    public function isRetryable(): bool
    {
        return true;
    }
}
