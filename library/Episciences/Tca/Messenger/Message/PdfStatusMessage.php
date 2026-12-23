<?php

declare(strict_types=1);

namespace Episciences\Tca\Messenger\Message;

use InvalidArgumentException;

/**
 * The rendering of a report PDF changed (PDF_STATUS webhook, or the polling backstop): download and archive it when
 * it succeeded.
 */
final readonly class PdfStatusMessage implements TcaMessage
{
    use FailureRow;

    /**
     * @param string|null $pdfId the PDF the status is about; null when the webhook payload does not name it, the
     *                           handler then uses the PDF recorded for the check (a single PDF is requested at a time)
     * @param string $status SUCCESS, FAILED or PENDING, as sent by Turnitin
     * @param int|null $webhookEventId event to mark processed, null when the message comes from polling
     */
    public function __construct(
        public string $submissionId,
        public ?string $pdfId,
        public string $status,
        public ?int $webhookEventId = null
    ) {
        if (trim($submissionId) === '' || ($pdfId !== null && trim($pdfId) === '')) {
            throw new InvalidArgumentException('The Turnitin submission id and PDF id must not be empty.');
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
        return 'pdf';
    }

    #[\Override]
    public function failureRow(): array
    {
        return [
            'submission_id' => $this->submissionId,
            'pdf_id' => $this->pdfId,
            'status' => $this->status,
            'webhook_event_id' => $this->webhookEventId,
        ];
    }

    #[\Override]
    public static function fromFailureRow(array $row): static
    {
        $pdfId = self::rowString($row, 'pdf_id');

        return new self(self::rowString($row, 'submission_id'), $pdfId !== '' ? $pdfId : null, self::rowString($row, 'status'), self::rowEventId($row));
    }
}
