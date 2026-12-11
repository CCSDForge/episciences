<?php

declare(strict_types=1);

namespace Episciences\Tca\Webhook;

/**
 * HTTP answer to a webhook call (spec §4.6). Turnitin sends the event again, for about 25 hours, unless it gets a 201.
 */
final readonly class WebhookResponse
{
    /** Event stored and queued, or nothing more to do with it (re-sent, not consumed, unusable): never sent again. */
    public const int ACCEPTED = 201;
    /** Missing or invalid signature: refused, Turnitin's re-sends will not change that. */
    public const int FORBIDDEN = 403;
    /** The body is larger than any Turnitin event: refused before it is read. */
    public const int TOO_LARGE = 413;
    /** Failure on our side (database, queue, configuration): Turnitin sends the event again. */
    public const int RETRY = 500;

    private function __construct(public int $status, public string $body)
    {
    }

    public static function accepted(): self
    {
        return new self(self::ACCEPTED, 'OK');
    }

    public static function forbidden(): self
    {
        return new self(self::FORBIDDEN, 'Invalid signature');
    }

    public static function tooLarge(): self
    {
        return new self(self::TOO_LARGE, 'Payload too large');
    }

    public static function retry(): self
    {
        return new self(self::RETRY, 'Temporary failure');
    }
}
