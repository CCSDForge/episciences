<?php

declare(strict_types=1);

namespace Episciences\Tca\Exception;

/**
 * 409 on PUT /submissions/{id}/similarity: "Submission has not been completed yet".
 * The report was requested before Turnitin finished processing the file (e.g. polling ahead of the webhook):
 * requesting it again later succeeds.
 */
final class SubmissionNotReadyException extends TcaApiException
{
    #[\Override]
    public function isRetryable(): bool
    {
        return true;
    }
}
