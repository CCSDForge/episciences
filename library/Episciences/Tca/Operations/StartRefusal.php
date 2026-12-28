<?php

declare(strict_types=1);

namespace Episciences\Tca\Operations;

/**
 * Why a similarity check was not started.
 */
enum StartRefusal: string
{
    /** The Turnitin maintenance mode is on. */
    case MAINTENANCE = 'maintenance';
    /** No paper version with this DOCID. */
    case UNKNOWN_PAPER = 'unknown_paper';
    /** The journal of the paper has not switched the similarity check on (journal settings). */
    case JOURNAL_DISABLED = 'journal_disabled';
    /** A check of the version is running or blocked (tca:status, tca:retry). */
    case ALREADY_OPEN = 'already_open';
}
