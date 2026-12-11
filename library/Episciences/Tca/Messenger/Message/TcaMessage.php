<?php

declare(strict_types=1);

namespace Episciences\Tca\Messenger\Message;

/**
 * A message of the "tca" queue. It designates its check either by the check id (started by Episciences) or by the
 * Turnitin submission id (webhooks and polling), so that a message given up after its last retry can mark its check
 * FAILED.
 */
interface TcaMessage
{
    /** Id of the row of tca_submissions, when the message knows it. */
    public function checkId(): ?int;

    /** Turnitin submission id, when the message knows it. */
    public function submissionId(): ?string;

    /** Received webhook event the message comes from, null when it comes from Episciences or from polling. */
    public function webhookEventId(): ?int;

    /** Name of the message in the dispatch-failure store (action column, at most 16 characters). */
    public static function action(): string;

    /**
     * Columns of the dispatch-failure store holding the message (DbalTcaEnqueueFailureStore).
     *
     * @return array<string, int|string|null>
     */
    public function failureRow(): array;

    /**
     * The message of a dispatch-failure row, to replay it.
     *
     * @param array<string, mixed> $row
     * @throws \InvalidArgumentException the row does not describe a valid message
     */
    public static function fromFailureRow(array $row): static;
}
