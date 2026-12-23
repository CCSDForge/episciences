<?php

declare(strict_types=1);

namespace Episciences\Tca\Webhook;

use Episciences\Tca\Dto\Payload;
use Episciences\Tca\Dto\WebhookEventType;
use Episciences\Tca\Enqueue\TcaQueue;
use Episciences\Tca\Repository\WebhookEventRepository;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Handles a Turnitin webhook call (spec §4.1, §4.6): verify the signature, store the event, queue its message, answer.
 *
 * Nothing else happens here: no call to Turnitin, no read of the scores, no PDF download, no change to the checks.
 * The worker does it, so that the answer is immediate and Turnitin never times out and sends the event again.
 *
 * Answers:
 * - 403 when the signature is missing or wrong;
 * - 500 when no signing secret is configured (our fault: Turnitin keeps the event and sends it again);
 * - 201 once the event is stored and its message queued; also for a re-sent event already queued, an event type the
 *   integration does not consume, and a signed body that cannot be used (sending it again would not help);
 * - 500 when the event cannot be stored or queued: the event stays RECEIVED, Turnitin sends it again, and the re-sent
 *   event is queued then (RecordedWebhookEvent::needsDispatch()). Once queued, the event is QUEUED: a copy re-sent
 *   because our 201 got lost is only acknowledged.
 */
final readonly class WebhookReceiver
{
    /** Largest accepted body. Turnitin events are a few kilobytes; the endpoint is reachable without authentication. */
    public const int MAX_BODY_BYTES = 1_048_576;

    public function __construct(
        private WebhookSignature $signature,
        private WebhookEventRepository $events,
        private TcaQueue $queue,
        private LoggerInterface $logger
    ) {
    }

    /**
     * @param string|null $eventType X-Turnitin-EventType header
     * @param string|null $signature X-Turnitin-Signature header
     * @param string $rawBody request body exactly as received
     */
    public function receive(?string $eventType, ?string $signature, string $rawBody): WebhookResponse
    {
        $eventType = $this->eventType($eventType);
        $context = ['event_type' => $eventType, 'body_sha256' => WebhookEventRepository::hash($rawBody)];

        if (!$this->signature->isConfigured()) {
            // Our configuration fault, not the caller's: Turnitin keeps the event and sends it again once it is fixed
            $this->logger->error('Turnitin webhook not handled: no signing secret configured (TCA.WEBHOOK_SECRET in config/pwd.json)', $context);

            return WebhookResponse::retry();
        }

        if (!$this->signature->isValid($rawBody, $signature)) {
            $this->logger->warning('Turnitin webhook refused: missing or invalid signature', $context);

            return WebhookResponse::forbidden();
        }

        try {
            $payload = Payload::fromJson($rawBody);
        } catch (InvalidArgumentException $e) {
            $this->logger->error('Turnitin webhook with a signed body that is not JSON: acknowledged, not used', $context + ['reason' => $e->getMessage()]);

            return WebhookResponse::accepted();
        }

        // Spec §4.10: the full payload of each callback is logged (owner names and e-mails are redacted by the logger)
        $this->logger->info('Turnitin webhook received', $context + ['payload' => $payload->toArray()]);

        try {
            return $this->store(WebhookEventType::fromApi($eventType), $eventType, $payload, $rawBody, $context);
        } catch (Throwable $e) {
            $this->logger->error('Turnitin webhook not stored or not queued: answered 500, Turnitin will send it again', $context + [
                'exception' => $e::class,
                'reason' => $e->getMessage(),
            ]);

            return WebhookResponse::retry();
        }
    }

    /**
     * @param array<string, mixed> $context
     * @throws Throwable the event could not be stored or queued
     */
    private function store(WebhookEventType $type, string $rawType, Payload $payload, string $rawBody, array $context): WebhookResponse
    {
        $event = $this->events->record($rawType, WebhookMessages::submissionIdOf($type, $payload), $rawBody);
        $context['webhook_event_id'] = $event->id;

        if (!$event->needsDispatch()) {
            $this->logger->info('Turnitin webhook already received: acknowledged, not queued again', $context + ['status' => $event->status->value]);

            return WebhookResponse::accepted();
        }

        try {
            $message = WebhookMessages::of($type, $payload, $event->id);
        } catch (InvalidArgumentException $e) {
            $this->events->markFailed($event->id);
            $this->logger->error('Turnitin webhook without the fields the integration needs: acknowledged, left to the polling backstop', $context + ['reason' => $e->getMessage()]);

            return WebhookResponse::accepted();
        }

        if (!$message instanceof \Episciences\Tca\Messenger\Message\TcaMessage) {
            // Unknown event (added by Turnitin since) or not subscribed: logged and acknowledged, never an error
            $this->events->markIgnored($event->id);
            $this->logger->notice('Turnitin webhook of a type the integration does not consume: ignored', $context);

            return WebhookResponse::accepted();
        }

        $this->queue->send($message);
        // A copy re-sent while this one waits in the queue (our 201 got lost) is then only acknowledged
        $this->events->markQueued($event->id);

        return WebhookResponse::accepted();
    }

    /**
     * The X-Turnitin-EventType header as logged and stored: an event type name, cropped to its column. The header is
     * read before the signature check, from any caller.
     */
    private function eventType(?string $header): string
    {
        return substr((string)preg_replace('/[^A-Z0-9_]/', '', strtoupper((string)$header)), 0, WebhookEventRepository::EVENT_TYPE_MAX_LENGTH);
    }
}
