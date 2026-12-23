<?php

declare(strict_types=1);

namespace Episciences\Tca\Repository;

use DateTimeImmutable;
use Episciences\Tca\Dto\Payload;
use Episciences\Tca\Dto\TopMatch;
use InvalidArgumentException;

/**
 * A row of tca_submissions.
 */
final readonly class SubmissionRecord
{
    /**
     * @param list<TopMatch> $topMatches
     */
    public function __construct(
        public int $id,
        public int $docId,
        public int $paperId,
        public int $rvId,
        public ?int $ownerUid,
        public ?int $submitterUid,
        public ?string $submissionId,
        public SubmissionState $state,
        public ?SubmissionState $failedStep,
        public ?string $errorCode,
        public ?string $lastError,
        public ?float $overallMatchPercentage,
        public ?float $internetMatchPercentage,
        public ?float $publicationMatchPercentage,
        public ?float $submittedWorksMatchPercentage,
        public ?int $topSourceLargestMatchedWordCount,
        public array $topMatches,
        public ?string $pdfId,
        public ?string $pdfPath,
        public ?DateTimeImmutable $timeRequested,
        public ?DateTimeImmutable $timeGenerated,
        public DateTimeImmutable $statusChangedAt,
        public ?DateTimeImmutable $lastPolledAt,
        public DateTimeImmutable $createdAt,
        public ?DateTimeImmutable $purgedAt
    ) {
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        $row = new Payload($row);
        $failedStep = $row->optionalString('failed_step');

        return new self(
            (int)$row->optionalInt('id'),
            (int)$row->optionalInt('docid'),
            (int)$row->optionalInt('paperid'),
            (int)$row->optionalInt('rvid'),
            $row->optionalInt('owner_uid'),
            $row->optionalInt('submitter_uid'),
            $row->optionalString('submission_id'),
            // An unknown value can only come from a newer version of the code: read it as blocked, never as final
            SubmissionState::tryFrom((string)$row->optionalString('status')) ?? SubmissionState::FAILED,
            $failedStep !== null ? SubmissionState::tryFrom($failedStep) : null,
            $row->optionalString('error_code'),
            $row->optionalString('last_error'),
            $row->optionalFloat('overall_match_percentage'),
            $row->optionalFloat('internet_match_percentage'),
            $row->optionalFloat('publication_match_percentage'),
            $row->optionalFloat('submitted_works_match_percentage'),
            $row->optionalInt('top_source_largest_matched_word_count'),
            self::decodeTopMatches($row->optionalString('top_matches')),
            $row->optionalString('pdf_id'),
            $row->optionalString('pdf_path'),
            UtcDateTime::parse($row->optionalString('time_requested')),
            UtcDateTime::parse($row->optionalString('time_generated')),
            UtcDateTime::parse($row->optionalString('status_changed_at')) ?? new DateTimeImmutable('@0'),
            UtcDateTime::parse($row->optionalString('last_polled_at')),
            UtcDateTime::parse($row->optionalString('created_at')) ?? new DateTimeImmutable('@0'),
            UtcDateTime::parse($row->optionalString('purged_at'))
        );
    }

    /**
     * Blocked while POST /submissions was under way: Turnitin may have created and billed a submission whose id was
     * never received. An operator checks the Turnitin console before forcing a new creation (tca:retry --force).
     */
    public function needsManualCheck(): bool
    {
        return $this->failedStep === SubmissionState::CREATING
            && in_array($this->state, [SubmissionState::FAILED, SubmissionState::STALLED], true);
    }

    /**
     * The check in a log entry: ids and state, never a UID nor a score.
     *
     * @return array{check_id: int, docid: int, submission_id: ?string, state: string}
     */
    public function logContext(): array
    {
        return ['check_id' => $this->id, 'docid' => $this->docId, 'submission_id' => $this->submissionId, 'state' => $this->state->value];
    }

    /**
     * The top matches stored by SubmissionRepository::saveReport() (TopMatch::toArray()); none when unreadable.
     *
     * @return list<TopMatch>
     */
    private static function decodeTopMatches(?string $json): array
    {
        if ($json === null || $json === '') {
            return [];
        }

        try {
            return array_map(TopMatch::fromPayload(...), Payload::fromJson($json)->items());
        } catch (InvalidArgumentException) {
            return [];
        }
    }
}
