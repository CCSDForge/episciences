<?php

declare(strict_types=1);

namespace Episciences\Tca\Operations;

/**
 * Outcome of polling one check, with the status Turnitin reported (for tca:status --refresh).
 */
final readonly class PollResult
{
    /**
     * @param string $turnitinStatus status of the step at Turnitin (submission, report or PDF), or the failure reason
     */
    public function __construct(public PollOutcome $outcome, public string $turnitinStatus)
    {
    }
}
