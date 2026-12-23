<?php

declare(strict_types=1);

namespace Episciences\ReviewReport;

/**
 * Bibliographic description of a report in CSL JSON, as doi.org gives it: known here without waiting for doi.org
 */
final class ReportCitation
{
    public static function toCslJson(ReviewReport $report, string $publisher): string
    {
        $public = PublicReport::fromReport($report);

        return json_encode([
            'type' => 'peer-review',
            'title' => $public->title ?? '',
            'author' => array_map(self::author(...), $public->authors ?? []),
            'issued' => ['date-parts' => [array_map(intval(...), explode('-', $report->reportDate))]],
            'publisher' => $publisher,
            'DOI' => $report->doi,
            'URL' => 'https://doi.org/' . $report->doi,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * @return array<string, string>
     */
    private static function author(ReportAuthor $author): array
    {
        return array_filter([
            'given' => $author->given,
            'family' => $author->family,
            'ORCID' => $author->orcid === null ? '' : 'https://orcid.org/' . $author->orcid,
        ]);
    }
}
