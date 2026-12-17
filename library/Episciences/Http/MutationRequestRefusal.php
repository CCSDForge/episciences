<?php

declare(strict_types=1);

namespace Episciences\Http;

/**
 * Why a state-changing HTTP request was rejected before executing controller logic.
 */
enum MutationRequestRefusal
{
    /** Request was not sent with the POST method */
    case METHOD_NOT_ALLOWED;

    /** Request is missing a valid per-session CSRF token */
    case INVALID_TOKEN;

    public function httpStatusCode(): int
    {
        return match ($this) {
            self::METHOD_NOT_ALLOWED => 405,
            self::INVALID_TOKEN => 403,
        };
    }
}
