<?php

declare(strict_types=1);

namespace Episciences\Tca\Dto;

/**
 * Webhook event types (X-Turnitin-EventType header).
 */
enum WebhookEventType: string
{
    case SUBMISSION_COMPLETE = 'SUBMISSION_COMPLETE';
    case SIMILARITY_COMPLETE = 'SIMILARITY_COMPLETE';
    case SIMILARITY_UPDATED = 'SIMILARITY_UPDATED';
    case PDF_STATUS = 'PDF_STATUS';
    case GROUP_ATTACHMENT_COMPLETE = 'GROUP_ATTACHMENT_COMPLETE';
    /** Event added by Turnitin after this code was written: logged and acknowledged, never an error. */
    case UNKNOWN = 'UNKNOWN';

    public static function fromApi(?string $value): self
    {
        return self::tryFrom((string)$value) ?? self::UNKNOWN;
    }

    /**
     * Events the platform webhook subscribes to (spec §4.6).
     * SIMILARITY_UPDATED is left out: it is only sent when the viewer saves changes, and it is launched with
     * save_changes: false. GROUP_ATTACHMENT_COMPLETE is left out: group attachments are out of scope.
     *
     * @return list<self>
     */
    public static function subscribed(): array
    {
        return [self::SUBMISSION_COMPLETE, self::SIMILARITY_COMPLETE, self::PDF_STATUS];
    }
}
