<?php

declare(strict_types=1);

namespace Episciences\Tca\Dto;

/**
 * Processing status of a Turnitin submission (file upload and text extraction, not the similarity report).
 */
enum SubmissionStatus: string
{
    /** Created, no file uploaded yet. */
    case CREATED = 'CREATED';
    /** File uploaded, being processed. */
    case PROCESSING = 'PROCESSING';
    /** Processed: a similarity report can be requested. */
    case COMPLETE = 'COMPLETE';
    /** Processing failed, see the error code. */
    case ERROR = 'ERROR';
    /** Value added by Turnitin after this code was written. */
    case UNKNOWN = 'UNKNOWN';

    public static function fromApi(?string $value): self
    {
        return self::tryFrom((string)$value) ?? self::UNKNOWN;
    }
}
