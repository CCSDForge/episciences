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
            'given' => self::name($author->given),
            'family' => self::name($author->family),
            'ORCID' => $author->orcid === null ? '' : 'https://orcid.org/' . $author->orcid,
        ]);
    }

    /**
     * CiteProc escapes the title, not the names
     */
    private static function name(string $name): string
    {
        return trim(str_replace(['<', '>'], '', $name));
    }
}
