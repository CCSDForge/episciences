<?php

declare(strict_types=1);

namespace Episciences\ReviewReport;

use Episciences_Paper_Logger;

/**
 * Entries added to the history of a paper about its review report
 */
final class ReportLog
{
    /**
     * @param string $action Episciences_Paper_Logger::CODE_*
     * @param array<string, mixed> $detail
     * @param int|null $uid null for the automatic processing
     */
    public static function add(ReviewReport $report, string $action, array $detail = [], ?int $docId = null, ?int $uid = null): void
    {
        Episciences_Paper_Logger::log(
            $report->paperId,
            $docId ?? $report->docId,
            $action,
            $uid,
            $detail + ['halId' => $report->halDocument?->toString(), 'doi' => $report->doi],
            null,
            $report->rvid
        );
    }
}
