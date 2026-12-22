<?php

declare(strict_types=1);

namespace Episciences\ReviewReport;

/**
 * Registration of the DOI of a review report at Crossref (review_reports.doi_status)
 */
enum DoiStatus: string
{
    /** Reserved in Episciences, unknown to Crossref */
    case Assigned = 'assigned';
    /** Sent to Crossref, waiting for its answer */
    case Requested = 'requested';
    /** Registered: the DOI resolves */
    case Public = 'public';
    /** Rejected by Crossref */
    case Failed = 'failed';
}
