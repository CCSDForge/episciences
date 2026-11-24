<?php

declare(strict_types=1);

namespace Episciences\Tca\Exception;

/**
 * 409: the request conflicts with the state of the submission. Its meaning depends on the endpoint:
 * - PUT /submissions/{id}/original: a file was already uploaded, see FileAlreadyUploadedException;
 * - PUT /submissions/{id}/similarity: the submission is not processed yet, see SubmissionNotReadyException
 *   (not a ConflictException, since it is retryable);
 * - DELETE /submissions/{id}: the submission is in ERROR state;
 * - PDF download: the rendering failed.
 */
class ConflictException extends RequestRejectedException
{
}
