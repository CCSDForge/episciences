<?php

declare(strict_types=1);

namespace Episciences\Tca\Repository;

use Closure;
use DateTimeImmutable;
use InvalidArgumentException;
use Zend_Db_Adapter_Abstract;
use Zend_Db_Exception;

/**
 * Received Turnitin webhook events (table tca_webhook_events), kept 12 months (spec §4.6, §4.10).
 *
 * Turnitin events carry no id, and Turnitin confirmed that a re-sent event is byte-identical: the SHA-256 of the raw
 * body, under a unique index, recognizes a re-sent event. A regenerated report sends a new SIMILARITY_COMPLETE with
 * another time_generated, hence another hash: it is recorded as a new event, as it should.
 *
 * The payload of SUBMISSION_COMPLETE mirrors the submission (owner, submitter, title): the events of a submission are
 * deleted with it (deleteForSubmission()), by the GDPR and retention purges.
 */
class WebhookEventRepository
{
    public const string TABLE = 'tca_webhook_events';
    public const int EVENT_TYPE_MAX_LENGTH = 40;

    /** @var Closure(): DateTimeImmutable */
    private readonly Closure $clock;

    /**
     * @param Zend_Db_Adapter_Abstract|null $db defaults to the application database
     * @param (Closure(): DateTimeImmutable)|null $clock defaults to the current time
     */
    public function __construct(private ?Zend_Db_Adapter_Abstract $db = null, ?Closure $clock = null)
    {
        $this->clock = $clock ?? static fn(): DateTimeImmutable => new DateTimeImmutable();
    }

    public static function hash(string $rawBody): string
    {
        return hash('sha256', $rawBody);
    }

    /**
     * Stores an event as received, or finds it when the same body was already received.
     *
     * Inserting first and catching the duplicate key is safe when the same event arrives twice at once: the unique
     * index lets only one through.
     *
     * @param string $eventType X-Turnitin-EventType; an unknown long value is cropped, never refused
     * @param string $rawBody body exactly as received, before any decoding
     * @throws InvalidArgumentException the body is not JSON
     * @throws Zend_Db_Exception the database refused the event for another reason
     */
    public function record(string $eventType, ?string $submissionId, string $rawBody): RecordedWebhookEvent
    {
        if (!json_validate($rawBody)) {
            throw new InvalidArgumentException('The webhook body is not JSON: ' . json_last_error_msg());
        }

        $db = $this->db();
        $hash = self::hash($rawBody);

        try {
            $db->insert(self::TABLE, [
                'event_type' => substr($eventType, 0, self::EVENT_TYPE_MAX_LENGTH),
                'submission_id' => $submissionId,
                'body_sha256' => $hash,
                'payload' => $rawBody,
                'status' => WebhookEventStatus::RECEIVED->value,
                'received_at' => $this->now(),
            ]);
        } catch (Zend_Db_Exception $e) {
            $existing = DuplicateKey::isViolation($e) ? $this->findByHash($hash) : null;

            if (!$existing instanceof RecordedWebhookEvent) {
                throw $e;
            }

            return $existing;
        }

        return new RecordedWebhookEvent((int)$db->lastInsertId(self::TABLE, 'id'), true, WebhookEventStatus::RECEIVED);
    }

    /** Handed to the queue: a re-sent copy no longer needs to be queued (RecordedWebhookEvent::needsDispatch()). */
    public function markQueued(int $id): void
    {
        $this->db()->update(self::TABLE, ['status' => WebhookEventStatus::QUEUED->value], [
            'id = ?' => $id,
            'status = ?' => WebhookEventStatus::RECEIVED->value,
        ]);
    }

    public function markProcessed(int $id): void
    {
        $this->setStatus($id, WebhookEventStatus::PROCESSED);
    }

    public function markIgnored(int $id): void
    {
        $this->setStatus($id, WebhookEventStatus::IGNORED);
    }

    public function markFailed(int $id): void
    {
        $this->setStatus($id, WebhookEventStatus::FAILED);
    }

    /**
     * Whether an event of this type was received for the submission since the date: the polling backstop then knows
     * the webhook is not missing, only waiting in the queue.
     */
    /** Whether any webhook was received since $since (only signed webhooks are recorded). */
    public function anyReceivedSince(DateTimeImmutable $since): bool
    {
        $select = $this->db()->select()
            ->from(self::TABLE, ['id'])
            ->where('received_at >= ?', UtcDateTime::format($since))
            ->limit(1);

        return $this->db()->fetchOne($select) !== false;
    }

    public function receivedSince(string $submissionId, string $eventType, DateTimeImmutable $since): bool
    {
        $select = $this->db()->select()
            ->from(self::TABLE, ['id'])
            ->where('submission_id = ?', $submissionId)
            ->where('event_type = ?', $eventType)
            ->where('received_at >= ?', UtcDateTime::format($since))
            ->limit(1);

        return $this->db()->fetchOne($select) !== false;
    }

    /**
     * Deletes the events of a Turnitin submission (GDPR and retention purges).
     *
     * @return int number of events deleted
     */
    public function deleteForSubmission(string $submissionId): int
    {
        return $this->db()->delete(self::TABLE, ['submission_id = ?' => $submissionId]);
    }

    /**
     * Deletes the events received before the given date (12-month retention).
     *
     * @return int number of events deleted
     */
    public function purgeReceivedBefore(DateTimeImmutable $before): int
    {
        return $this->db()->delete(self::TABLE, ['received_at < ?' => UtcDateTime::format($before)]);
    }

    private function setStatus(int $id, WebhookEventStatus $status): void
    {
        $this->db()->update(self::TABLE, ['status' => $status->value, 'processed_at' => $this->now()], ['id = ?' => $id]);
    }

    private function findByHash(string $hash): ?RecordedWebhookEvent
    {
        $select = $this->db()->select()->from(self::TABLE, ['id', 'status'])->where('body_sha256 = ?', $hash);
        $row = $this->db()->fetchRow($select);

        if (!is_array($row)) {
            return null;
        }

        return new RecordedWebhookEvent(
            (int)$row['id'],
            false,
            WebhookEventStatus::tryFrom((string)$row['status']) ?? WebhookEventStatus::FAILED
        );
    }

    private function now(): string
    {
        return (string)UtcDateTime::format(($this->clock)());
    }

    private function db(): Zend_Db_Adapter_Abstract
    {
        return $this->db ??= DefaultDbAdapter::adapter();
    }
}
