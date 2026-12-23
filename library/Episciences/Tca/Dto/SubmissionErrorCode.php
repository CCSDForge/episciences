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

    /** Local codes (spec §4.7): the manuscript service gave no file, nothing was sent to Turnitin. */
    public const string MANUSCRIPT_UNAVAILABLE = 'MANUSCRIPT_UNAVAILABLE';
    public const string MANUSCRIPT_TOO_LARGE = 'MANUSCRIPT_TOO_LARGE';
    /** Local code: the journal switched the check off before the submission was created, nothing was billed. */
    public const string JOURNAL_DISABLED = 'JOURNAL_DISABLED';

    /** Unknown codes fall back to PROCESSING_ERROR, as the Turnitin documentation recommends. */
    public static function fromApi(?string $value): self
    {
        return self::tryFrom((string)$value) ?? self::PROCESSING_ERROR;
    }

    /**
     * Whether the error code, Turnitin's or local, refuses the file itself: a new check of the same file would end
     * the same way. False for a failure of Turnitin (PROCESSING_ERROR, unknown codes) and for a manuscript that could
     * not be obtained, which a new check may get.
     */
    public static function refusesTheFile(?string $code): bool
    {
        return match ($code) {
            self::MANUSCRIPT_TOO_LARGE => true,
            self::MANUSCRIPT_UNAVAILABLE, self::JOURNAL_DISABLED => false,
            default => self::fromApi($code) !== self::PROCESSING_ERROR,
        };
    }
}
