<?php

declare(strict_types=1);

namespace Episciences\Tca\Operations;

/**
 * What a run of the polling backstop did (tca:check-pending).
 */
final readonly class PollReport
{
    /**
     * @param int $polled checks asked to Turnitin
     * @param int $progressed checks whose step Turnitin had finished: their message was handed over
     * @param int $missingWebhooks of those, the ones whose webhook never arrived
     * @param int $errors checks Turnitin could not be asked about, or refused
     * @param list<int> $stalled ids of the checks marked STALLED
     * @param list<int> $stuckBeforeTurnitin ids of the checks still waiting for the worker (reported, not changed)
     */
    public function __construct(
        public int $polled,
        public int $progressed,
        public int $missingWebhooks,
        public int $errors,
        public array $stalled,
        public array $stuckBeforeTurnitin
    ) {
    }
}
