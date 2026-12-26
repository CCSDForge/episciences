<?php

declare(strict_types=1);

namespace Episciences\Crossref;

enum DoiSubmitStatus: string
{
    /** Crossref accepted the deposit for processing (or would have, in dry-run mode). */
    case Submitted = 'submitted';
    /** The deposit is identical to the last one sent (same hash): nothing was sent to Crossref. */
    case Unchanged = 'unchanged';
    /** Another process holds the deposit lock of the paper: nothing was sent, try again later. */
    case Busy = 'busy';
    /** A deposit rule was not met: nothing was sent to Crossref. */
    case Refused = 'refused';
    /** The Crossref XML could not be built or does not match the paper: nothing was sent. */
    case InvalidXml = 'invalid-xml';
    /** Update held back: the references could not be read, it would replace the ones already deposited. */
    case ReferencesUnavailable = 'references-unavailable';
    /** The deposit was sent but the HTTP request failed. */
    case HttpError = 'http-error';
    /**
     * Crossref accepted the deposit but its DOI status could not be saved: the paper must be
     * reconciled by hand (see docs/doi-management-workflow.md, Troubleshooting).
     */
    case SentNotRecorded = 'sent-not-recorded';
}
