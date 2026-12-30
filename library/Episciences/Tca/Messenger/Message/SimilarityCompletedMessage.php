<?php

declare(strict_types=1);

namespace Episciences\Tca\Messenger\Message;

use InvalidArgumentException;

/**
 * The similarity report is ready (SIMILARITY_COMPLETE webhook, or the polling backstop): fetch and store the scores,
 * then request the report PDF.
 *
 * The handler reads the report with GET /submissions/{id}/similarity (spec §4.1, step 27) rather than from the
 * event, so that polling and webhook take the same path.
 */
final readonly class SimilarityCompletedMessage implements TcaMessage
{
    use FailureRow;

    /**
     * @param int|null $webhookEventId event to mark processed, null when the message comes from polling
     */
    public function __construct(public string $submissionId, public ?int $webhookEventId = null)
    {
        if (trim($submissionId) === '') {
            throw new InvalidArgumentException('The Turnitin submission id must not be empty.');
        }
    }

    #[\Override]
    public function checkId(): ?int
    {
        return null;
    }

    #[\Override]
    public function submissionId(): string
    {
        return $this->submissionId;
    }

    #[\Override]
    public function webhookEventId(): ?int
    {
        return $this->webhookEventId;
    }

    #[\Override]
    public static function action(): string
    {
        return 'similarity';
    }

    #[\Override]
    public function failureRow(): array
    {
        return ['submission_id' => $this->submissionId, 'webhook_event_id' => $this->webhookEventId];
    }

    #[\Override]
    public static function fromFailureRow(array $row): static
    {
        return new self(self::rowString($row, 'submission_id'), self::rowEventId($row));
    }
}
