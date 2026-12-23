<?php

declare(strict_types=1);

namespace Episciences\Hal\Sword;

/**
 * Status of a document version in HAL, as the API names it
 */
enum DocumentStatus: string
{
    /** Online */
    case Accept = 'accept';
    /** Online, and a newer version exists */
    case Replace = 'replace';
    /** Waiting for the moderation */
    case Verify = 'verify';
    /** The moderators asked for changes */
    case Update = 'update';
    /** Refused, or deleted */
    case Delete = 'delete';

    public function isOnline(): bool
    {
        return match ($this) {
            self::Accept, self::Replace => true,
            self::Verify, self::Update, self::Delete => false,
        };
    }
}
