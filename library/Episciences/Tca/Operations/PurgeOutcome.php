<?php

declare(strict_types=1);

namespace Episciences\Tca\Operations;

/**
 * What erasing a check did.
 */
enum PurgeOutcome: string
{
    /** Erased at Turnitin and locally. */
    case PURGED = 'purged';
    /**
     * Erased locally, but the check was being created, or was interrupted during the creation, of its Turnitin
     * submission: a billed submission holding the manuscript may exist at Turnitin with an unknown id. A running worker
     * deletes it; otherwise, to find and delete in the Turnitin console.
     */
    case PURGED_CHECK_TURNITIN_CONSOLE = 'purged_check_turnitin_console';
    /** Turnitin could not delete the submission, or the check kept changing: left untouched, to run again. */
    case FAILED = 'failed';
}
