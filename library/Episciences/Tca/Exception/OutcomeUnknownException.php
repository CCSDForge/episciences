<?php

declare(strict_types=1);

namespace Episciences\Tca\Exception;

/**
 * A non-idempotent call (POST /submissions, POST /webhooks) failed in a way that does not tell whether Turnitin
 * processed it: timeout or connection lost after the request was sent, or a 5xx other than 503.
 *
 * Not retryable on purpose, although the failure looks transient: sending POST /submissions again could create and
 * bill a second submission, and Turnitin offers no way to find the first one. The case is left to an operator
 * (tca:retry), who can check the Turnitin console first.
 */
final class OutcomeUnknownException extends TcaApiException
{
    #[\Override]
    public function isRetryable(): bool
    {
        return false;
    }
}
