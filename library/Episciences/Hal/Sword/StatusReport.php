<?php

declare(strict_types=1);

namespace Episciences\Hal\Sword;

/**
 * Status of a document version, with the comment of the moderators (changes asked for, reason of the refusal)
 */
final readonly class StatusReport
{
    public function __construct(
        public DocumentStatus $status,
        public string $comment = '',
    ) {
    }
}
