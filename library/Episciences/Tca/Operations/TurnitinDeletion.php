<?php

declare(strict_types=1);

namespace Episciences\Tca\Operations;

/**
 * What the DELETE of a submission at Turnitin gave, for CheckPurger.
 */
enum TurnitinDeletion
{
    /** Deleted, already gone, or no submission to delete. */
    case DONE;
    /** Refused for good by Turnitin (409: a submission it will not delete): to delete in its console. */
    case REFUSED;
    /** Failed (unreachable, error): nothing local is touched, the purge is run again. */
    case FAILED;
}
