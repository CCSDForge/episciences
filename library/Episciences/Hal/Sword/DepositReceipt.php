<?php

declare(strict_types=1);

namespace Episciences\Hal\Sword;

use SensitiveParameter;

/**
 * Answer of HAL to an accepted request
 */
final readonly class DepositReceipt
{
    /**
     * @param HalId|null $document null only for a test request (X-test), HAL having created nothing
     * @param string|null $password password of the document in HAL, to claim its ownership
     */
    public function __construct(
        public ?HalId $document,
        #[SensitiveParameter]
        public ?string $password = null,
        public ?string $url = null,
    ) {
    }
}
