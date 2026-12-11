<?php

declare(strict_types=1);

namespace Episciences\Tca\Messenger\Message;

use InvalidArgumentException;

/**
 * Starts or resumes a similarity check: fetch the manuscript, create the Turnitin submission, upload the file.
 * Sent by tca:submit and the Lot 2 button (spec §4.1), and by tca:retry for a check blocked before the upload.
 *
 * The check row is created before the message (state QUEUED), which guarantees a single open check per version.
 */
final readonly class CheckSimilarityMessage implements TcaMessage
{
    use FailureRow;

    public function __construct(public int $checkId, public int $docId)
    {
        if ($checkId <= 0 || $docId <= 0) {
            throw new InvalidArgumentException('The check id and the DOCID must be positive integers.');
        }
    }

    #[\Override]
    public function checkId(): int
    {
        return $this->checkId;
    }

    #[\Override]
    public function submissionId(): ?string
    {
        return null;
    }

    #[\Override]
    public function webhookEventId(): ?int
    {
        return null;
    }

    #[\Override]
    public static function action(): string
    {
        return 'check';
    }

    #[\Override]
    public function failureRow(): array
    {
        return ['check_id' => $this->checkId, 'docid' => $this->docId];
    }

    #[\Override]
    public static function fromFailureRow(array $row): static
    {
        return new self((int)self::rowString($row, 'check_id'), (int)self::rowString($row, 'docid'));
    }
}
