<?php

declare(strict_types=1);

namespace Episciences\Tca\Dto;

use DateTimeImmutable;

/**
 * One of the main sources matched by a similarity report.
 */
final readonly class TopMatch
{
    public function __construct(
        public ?float $percentage,
        public ?string $submissionId,
        public ?string $sourceType,
        public ?int $matchedWordCountTotal,
        public ?DateTimeImmutable $submittedDate,
        public ?string $institutionName,
        public ?string $name
    ) {
    }

    public static function fromPayload(Payload $payload): self
    {
        return new self(
            $payload->optionalFloat('percentage'),
            $payload->optionalString('submission_id'),
            $payload->optionalString('source_type'),
            $payload->optionalInt('matched_word_count_total'),
            $payload->optionalDate('submitted_date'),
            $payload->optionalString('institution_name'),
            $payload->optionalString('name')
        );
    }

    /**
     * Shape stored in the top_matches JSON column.
     *
     * @return array<string, float|int|string|null>
     */
    public function toArray(): array
    {
        return [
            'percentage' => $this->percentage,
            'submission_id' => $this->submissionId,
            'source_type' => $this->sourceType,
            'matched_word_count_total' => $this->matchedWordCountTotal,
            'submitted_date' => $this->submittedDate?->format('Y-m-d'),
            'institution_name' => $this->institutionName,
            'name' => $this->name,
        ];
    }
}
