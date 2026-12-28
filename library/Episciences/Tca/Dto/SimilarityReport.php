<?php

declare(strict_types=1);

namespace Episciences\Tca\Dto;

use DateTimeImmutable;

/**
 * Summary of a similarity report: response of GET /submissions/{id}/similarity and body of the
 * SIMILARITY_COMPLETE webhook (same fields, plus metadata.custom).
 *
 * The percentages are only meaningful once the status is COMPLETE. The per-repository percentages are null when the
 * repository is not licensed or is excluded.
 */
final readonly class SimilarityReport
{
    /**
     * @param list<TopMatch> $topMatches
     */
    public function __construct(
        public string $submissionId,
        public SimilarityStatus $status,
        public ?float $overallMatchPercentage = null,
        public ?float $internetMatchPercentage = null,
        public ?float $publicationMatchPercentage = null,
        public ?float $submittedWorksMatchPercentage = null,
        public ?int $topSourceLargestMatchedWordCount = null,
        public array $topMatches = [],
        public ?DateTimeImmutable $timeRequested = null,
        public ?DateTimeImmutable $timeGenerated = null,
        public ?string $custom = null
    ) {
    }

    /**
     * @throws \InvalidArgumentException the submission id is missing
     */
    public static function fromPayload(Payload $payload): self
    {
        return new self(
            $payload->requiredString('submission_id'),
            SimilarityStatus::fromApi($payload->optionalString('status')),
            $payload->optionalFloat('overall_match_percentage'),
            $payload->optionalFloat('internet_match_percentage'),
            $payload->optionalFloat('publication_match_percentage'),
            $payload->optionalFloat('submitted_works_match_percentage'),
            $payload->optionalInt('top_source_largest_matched_word_count'),
            array_map(TopMatch::fromPayload(...), $payload->objectList('top_matches')),
            $payload->optionalTimestamp('time_requested'),
            $payload->optionalTimestamp('time_generated'),
            $payload->object('metadata')->optionalString('custom')
        );
    }

    public function isComplete(): bool
    {
        return $this->status === SimilarityStatus::COMPLETE;
    }
}
