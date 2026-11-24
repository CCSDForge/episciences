<?php

declare(strict_types=1);

namespace Episciences\Tca\Dto;

/**
 * Asynchronous error codes of a submission in ERROR state (spec §4.7). They are final: never retried automatically.
 *
 * Turnitin warns that the list will grow: an unknown code is to be handled like PROCESSING_ERROR.
 * The raw value is kept by the Submission DTO, so that a new code still reaches the logs and the database.
 */
enum SubmissionErrorCode: string
{
    case UNSUPPORTED_FILETYPE = 'UNSUPPORTED_FILETYPE';
    case PROCESSING_ERROR = 'PROCESSING_ERROR';
    case CANNOT_EXTRACT_TEXT = 'CANNOT_EXTRACT_TEXT';
    case TOO_LITTLE_TEXT = 'TOO_LITTLE_TEXT';
    case TOO_MUCH_TEXT = 'TOO_MUCH_TEXT';
    case TOO_MANY_PAGES = 'TOO_MANY_PAGES';
    case FILE_LOCKED = 'FILE_LOCKED';
    case CORRUPT_FILE = 'CORRUPT_FILE';

    /** Unknown codes fall back to PROCESSING_ERROR, as the Turnitin documentation recommends. */
    public static function fromApi(?string $value): self
    {
        return self::tryFrom((string)$value) ?? self::PROCESSING_ERROR;
    }
}
