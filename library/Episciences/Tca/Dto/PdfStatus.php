<?php

declare(strict_types=1);

namespace Episciences\Tca\Dto;

/**
 * Status of a similarity report PDF rendering.
 */
enum PdfStatus: string
{
    case PENDING = 'PENDING';
    case SUCCESS = 'SUCCESS';
    case FAILED = 'FAILED';
    case UNKNOWN = 'UNKNOWN';

    public static function fromApi(?string $value): self
    {
        return self::tryFrom((string)$value) ?? self::UNKNOWN;
    }
}
