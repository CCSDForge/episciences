<?php

declare(strict_types=1);

namespace Episciences\ReviewReport;

/**
 * Address of the public page of a review report. Its absolute form is the one declared with the DOI: it must not change.
 */
final class ReportUrl
{
    /**
     * Path on the site of the journal
     */
    public static function path(int $paperId): string
    {
        return sprintf('/%d/review', $paperId);
    }

    /**
     * @param string $journalCode RVCODE
     */
    public static function absolute(string $journalCode, int $paperId): string
    {
        return sprintf('https://%s.%s%s', $journalCode, DOMAIN, self::path($paperId));
    }
}
