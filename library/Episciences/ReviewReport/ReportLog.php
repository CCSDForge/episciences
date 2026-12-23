<?php

declare(strict_types=1);

namespace Episciences\ReviewReport;

use Episciences_Paper_Logger;

/**
 * Entries that the automatic processing adds to the history of a paper, in the name of no user
 */
final class ReportLog
{
    /**
     * @param string $action Episciences_Paper_Logger::CODE_*
     * @param array<string, mixed> $detail
     */
    public static function add(ReviewReport $report, string $action, array $detail = [], ?int $docId = null): void
    {
        Episciences_Paper_Logger::log(
            $report->paperId,
            $docId ?? $report->docId,
            $action,
            null,
            $detail + ['halId' => $report->halDocument?->toString(), 'doi' => $report->doi],
            null,
            $report->rvid
        );
    }
}
