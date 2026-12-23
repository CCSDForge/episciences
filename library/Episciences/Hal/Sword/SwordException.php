<?php

declare(strict_types=1);

namespace Episciences\Hal\Sword;

use RuntimeException;
use Throwable;

/**
 * A request to the HAL SWORD API that did not succeed
 */
class SwordException extends RuntimeException
{
    /**
     * @param int|null $statusCode HTTP status, null when HAL did not answer
     */
    final public function __construct(
        string $message,
        public readonly ?int $statusCode = null,
        public readonly ?HalId $document = null,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, $statusCode ?? 0, $previous);
    }
}
