<?php

declare(strict_types=1);

namespace Episciences\Tca\Dto;

use DateTimeImmutable;

/**
 * A Turnitin submission: response of POST /submissions and GET /submissions/{id}, and body of the
 * SUBMISSION_COMPLETE webhook (same fields, plus metadata.custom).
 */
final readonly class Submission
{
    public const string CAPABILITY_SIMILARITY = 'SIMILARITY';

    /**
     * @param string|null $errorCode raw error code when status is ERROR, kept even when it is unknown to this code
     * @param int|null $pageCount null until the status is COMPLETE
     * @param int|null $wordCount null until the status is COMPLETE
     * @param string|null $custom metadata.custom, the correlation JSON string sent at creation (webhook bodies)
     * @param list<string> $capabilities what the processed submission can do: INDEX, SIMILARITY, VIEWER
     */
    public function __construct(
        public string $id,
        public SubmissionStatus $status,
        public ?string $errorCode = null,
        public ?DateTimeImmutable $createdTime = null,
        public ?int $pageCount = null,
        public ?int $wordCount = null,
        public ?string $custom = null,
        public array $capabilities = []
    ) {
    }

    /**
     * @throws \InvalidArgumentException the submission id is missing
     */
    public static function fromPayload(Payload $payload): self
    {
        return new self(
            $payload->requiredString('id'),
            SubmissionStatus::fromApi($payload->optionalString('status')),
            $payload->optionalString('error_code'),
            $payload->optionalTimestamp('created_time'),
            $payload->optionalInt('page_count'),
            $payload->optionalInt('word_count'),
            $payload->object('metadata')->optionalString('custom'),
            $payload->stringList('capabilities')
        );
    }

    /**
     * A COMPLETE submission can still lack the SIMILARITY capability: a report can only be requested when it has it.
     */
    public function canGenerateReport(): bool
    {
        return $this->status === SubmissionStatus::COMPLETE && in_array(self::CAPABILITY_SIMILARITY, $this->capabilities, true);
    }

    /** Error code mapped to the known list; unknown codes read as PROCESSING_ERROR. Null unless in ERROR. */
    public function knownErrorCode(): ?SubmissionErrorCode
    {
        return $this->status === SubmissionStatus::ERROR ? SubmissionErrorCode::fromApi($this->errorCode) : null;
    }
}
