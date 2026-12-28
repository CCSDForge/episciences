<?php

declare(strict_types=1);

namespace Episciences\Crossref;

/**
 * Outcome of DoiUpdater::submit() for one paper.
 */
final class DoiSubmitResult
{
    private function __construct(
        public readonly DoiSubmitStatus $status,
        public readonly string $message,
        public readonly ?string $xmlHash = null,
    ) {
    }

    public static function submitted(string $message, string $xmlHash): self
    {
        return new self(DoiSubmitStatus::Submitted, $message, $xmlHash);
    }

    public static function unchanged(string $xmlHash): self
    {
        return new self(DoiSubmitStatus::Unchanged, 'identical to the last deposit sent', $xmlHash);
    }

    public static function sentNotRecorded(string $message, string $xmlHash): self
    {
        return new self(DoiSubmitStatus::SentNotRecorded, $message, $xmlHash);
    }

    public static function busy(string $reason): self
    {
        return new self(DoiSubmitStatus::Busy, $reason);
    }

    public static function refused(string $reason): self
    {
        return new self(DoiSubmitStatus::Refused, $reason);
    }

    public static function invalidXml(string $reason): self
    {
        return new self(DoiSubmitStatus::InvalidXml, $reason);
    }

    public static function referencesUnavailable(string $reason): self
    {
        return new self(DoiSubmitStatus::ReferencesUnavailable, $reason);
    }

    public static function httpError(string $message, string $xmlHash): self
    {
        return new self(DoiSubmitStatus::HttpError, $message, $xmlHash);
    }

    public function isSubmitted(): bool
    {
        return $this->status === DoiSubmitStatus::Submitted;
    }

    /** The deposit reached Crossref but its DOI status was not saved. */
    public function isSentNotRecorded(): bool
    {
        return $this->status === DoiSubmitStatus::SentNotRecorded;
    }
}
