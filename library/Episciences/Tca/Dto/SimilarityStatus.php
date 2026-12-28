<?php

declare(strict_types=1);

namespace Episciences\Tca\Dto;

/**
 * Status of a similarity report.
 */
enum SimilarityStatus: string
{
    case PROCESSING = 'PROCESSING';
    case COMPLETE = 'COMPLETE';
    case UNKNOWN = 'UNKNOWN';

    public static function fromApi(?string $value): self
    {
        return self::tryFrom((string)$value) ?? self::UNKNOWN;
    }
}
