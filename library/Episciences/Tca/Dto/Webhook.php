<?php

declare(strict_types=1);

namespace Episciences\Tca\Dto;

use DateTimeImmutable;

/**
 * A webhook registered for the integration scope: response of POST /webhooks and items of GET /webhooks.
 * The signing secret is never returned by Turnitin.
 */
final readonly class Webhook
{
    /**
     * @param list<string> $eventTypes raw event type names, unknown ones included
     */
    public function __construct(
        public string $id,
        public string $url,
        public array $eventTypes,
        public ?string $description = null,
        public ?DateTimeImmutable $createdTime = null
    ) {
    }

    /**
     * @throws \InvalidArgumentException the id or the URL is missing
     */
    public static function fromPayload(Payload $payload): self
    {
        return new self(
            $payload->requiredString('id'),
            $payload->requiredString('url'),
            $payload->stringList('event_types'),
            $payload->optionalString('description'),
            $payload->optionalTimestamp('created_time')
        );
    }

    public function subscribesTo(WebhookEventType $eventType): bool
    {
        return in_array($eventType->value, $this->eventTypes, true);
    }
}
