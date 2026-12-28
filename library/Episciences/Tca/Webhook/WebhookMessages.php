<?php

declare(strict_types=1);

namespace Episciences\Tca\Webhook;

use Episciences\Tca\Dto\Payload;
use Episciences\Tca\Dto\Submission;
use Episciences\Tca\Dto\WebhookEventType;
use Episciences\Tca\Messenger\Message\PdfStatusMessage;
use Episciences\Tca\Messenger\Message\SimilarityCompletedMessage;
use Episciences\Tca\Messenger\Message\SubmissionCompletedMessage;
use Episciences\Tca\Messenger\Message\TcaMessage;
use InvalidArgumentException;

/**
 * The queue message of a webhook event. The event only names what changed: the handlers read the rest.
 *
 * - SUBMISSION_COMPLETE carries the submission itself (same body as GET /submissions/{id}): its id is "id".
 * - SIMILARITY_COMPLETE and PDF_STATUS name the submission in "submission_id".
 * - The PDF id of PDF_STATUS is read from "pdf_id" only. When it is missing, the handler uses the PDF recorded for
 *   the check: a single PDF is requested at a time, so it is the right one, whatever the payload calls its id.
 */
final class WebhookMessages
{
    /**
     * Turnitin ids are UUIDs: anything else is not taken for an id, nor stored (ascii columns of 64 characters).
     */
    private const string ID_PATTERN = '/^[A-Za-z0-9_-]{1,64}$/';

    /** Submission the event is about, null when the payload does not name one (unknown event types). */
    public static function submissionIdOf(WebhookEventType $type, Payload $payload): ?string
    {
        return self::id($payload, $type === WebhookEventType::SUBMISSION_COMPLETE ? 'id' : 'submission_id');
    }

    /**
     * @return TcaMessage|null null for an event type the integration does not consume
     * @throws InvalidArgumentException a consumed event without the submission id
     */
    public static function of(WebhookEventType $type, Payload $payload, int $eventId): ?TcaMessage
    {
        if (!in_array($type, WebhookEventType::subscribed(), true)) {
            return null;
        }

        $submissionId = self::submissionIdOf($type, $payload)
            ?? throw new InvalidArgumentException(sprintf('The %s event names no valid submission id.', $type->value));

        return match ($type) {
            WebhookEventType::SUBMISSION_COMPLETE => SubmissionCompletedMessage::fromSubmission(Submission::fromPayload($payload), $eventId),
            WebhookEventType::SIMILARITY_COMPLETE => new SimilarityCompletedMessage($submissionId, $eventId),
            WebhookEventType::PDF_STATUS => new PdfStatusMessage($submissionId, self::id($payload, 'pdf_id'), (string)$payload->optionalString('status'), $eventId),
            default => null,
        };
    }

    private static function id(Payload $payload, string $key): ?string
    {
        $id = $payload->optionalString($key);

        return $id !== null && preg_match(self::ID_PATTERN, $id) === 1 ? $id : null;
    }
}
