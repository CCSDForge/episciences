<?php

declare(strict_types=1);

namespace Episciences\ReviewReport;

/**
 * Relation from the paper to the DOI of its review report (review_reports.relation_status)
 */
enum RelationStatus: string
{
    case Pending = 'pending';
    case Done = 'done';
}
