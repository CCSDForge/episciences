<?php

declare(strict_types=1);

namespace Episciences\ReviewReport;

/**
 * Presence of the DOI of the report in its HAL record (review_reports.hal_doi_status)
 */
enum HalDoiStatus: string
{
    case Pending = 'pending';
    case Present = 'present';
    case Failed = 'failed';
}
