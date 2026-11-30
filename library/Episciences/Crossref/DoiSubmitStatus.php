<?php

declare(strict_types=1);

namespace Episciences\Crossref;

enum DoiSubmitStatus: string
{
    /** Crossref accepted the deposit for processing (or would have, in dry-run mode). */
    case Submitted = 'submitted';
    /** The deposit is identical to the last one sent (same hash): nothing was sent to Crossref. */
    case Unchanged = 'unchanged';
    /** A deposit rule was not met: nothing was sent to Crossref. */
    case Refused = 'refused';
    /** The Crossref XML could not be built or does not match the paper: nothing was sent. */
    case InvalidXml = 'invalid-xml';
    /** The deposit was sent but the HTTP request failed. */
    case HttpError = 'http-error';
}
