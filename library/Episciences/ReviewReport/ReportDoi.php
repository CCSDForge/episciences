<?php

declare(strict_types=1);

namespace Episciences\ReviewReport;

use InvalidArgumentException;

/**
 * DOI of a review report: the suffix of the DOI of the paper followed by ".review", with the current prefix of
 * the journal. Crossref refuses a new DOI under a former prefix, which the DOI of the paper may still have.
 */
final class ReportDoi
{
    private const string SUFFIX = '.review';

    /** Size of review_reports.doi */
    private const int MAX_LENGTH = 255;

    public static function forPaper(string $paperDoi, string $journalPrefix): string
    {
        if (preg_match('~^10\.\d{4,9}$~D', $journalPrefix) !== 1) {
            throw new InvalidArgumentException('The DOI prefix of the journal is not valid');
        }

        if (preg_match('~^10\.\d{4,9}/([\x21-\x7E]+)$~D', trim($paperDoi), $matches) !== 1) {
            throw new InvalidArgumentException('The DOI of the paper is not valid');
        }

        $doi = $journalPrefix . '/' . $matches[1] . self::SUFFIX;

        if (strlen($doi) > self::MAX_LENGTH) {
            throw new InvalidArgumentException('The DOI of the review report is too long');
        }

        return $doi;
    }
}
