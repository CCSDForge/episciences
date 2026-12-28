<?php

declare(strict_types=1);

namespace Episciences\Tca\Report;

use RuntimeException;

/**
 * The report PDF cannot be stored: the journal no longer exists, or its files directory is not writable.
 * Final for the check (retrying gives the same result until an operator fixes it); the message names no path.
 */
final class ReportStorageException extends RuntimeException
{
}
