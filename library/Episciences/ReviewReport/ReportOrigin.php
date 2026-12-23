<?php

declare(strict_types=1);

namespace Episciences\ReviewReport;

/**
 * How the review report entered Episciences (review_reports.origin)
 */
enum ReportOrigin: string
{
    /** Deposited in HAL by Episciences */
    case Deposit = 'deposit';
    /** Already in HAL */
    case Existing = 'existing';
}
