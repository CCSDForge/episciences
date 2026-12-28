<?php

declare(strict_types=1);

namespace Episciences\Tca\Messenger\Message;

use Episciences\Tca\Dto\Submission;
use Episciences\Tca\Dto\SubmissionStatus;
use InvalidArgumentException;

/**
 * Turnitin finished processing the file (SUBMISSION_COMPLETE webhook, or the polling backstop): request the similarity
 * report, or record the error code.
 *
 * Carries what the handler needs from the event, so that it does not call Turnitin again.
 */
final readonly class SubmissionCompletedMessage implements TcaMessage
{
    use FailureRow;

    /**
     * @param list<string> $capabilities
     * @param int|null $webhookEventId event to mark processed, null when the message comes from polling
     */
    public function __construct(
        public string $submissionId,
        public string $status,
        public ?string $errorCode = null,
        public array $capabilities = [],
        public ?int $webhookEventId = null
    ) {
        if (trim($submissionId) === '') {
            throw new InvalidArgumentException('The Turnitin submission id must not be empty.');
        }
    }

    public static function fromSubmission(Submission $submission, ?int $webhookEventId = null): self
    {
        return new self($submission->id, $submission->status->value, $submission->errorCode, $submission->capabilities, $webhookEventId);
    }

    public function toSubmission(): Submission
    {
        return new Submission($this->submissionId, SubmissionStatus::fromApi($this->status), $this->errorCode, capabilities: $this->capabilities);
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
        return 'submission';
    }

    #[\Override]
    public function failureRow(): array
    {
        return [
            'submission_id' => $this->submissionId,
            'status' => $this->status,
            'error_code' => $this->errorCode,
            'capabilities' => implode(',', $this->capabilities),
            'webhook_event_id' => $this->webhookEventId,
        ];
    }

    #[\Override]
    public static function fromFailureRow(array $row): static
    {
        $errorCode = self::rowString($row, 'error_code');
        $capabilities = self::rowString($row, 'capabilities');

        return new self(
            self::rowString($row, 'submission_id'),
            self::rowString($row, 'status'),
            $errorCode !== '' ? $errorCode : null,
            $capabilities !== '' ? explode(',', $capabilities) : [],
            self::rowEventId($row)
        );
    }
}
