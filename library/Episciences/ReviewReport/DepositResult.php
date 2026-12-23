<?php

declare(strict_types=1);

namespace Episciences\ReviewReport;

/**
 * Outcome of a deposit, with the explanation HAL gave for a refusal
 */
final readonly class DepositResult
{
    public function __construct(
        public DepositOutcome $outcome,
        public string $detail = '',
    ) {
    }
}
