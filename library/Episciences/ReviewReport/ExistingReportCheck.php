<?php

declare(strict_types=1);

namespace Episciences\ReviewReport;

use Episciences\ReviewReport\Hal\ReportRecord;

/**
 * Tells whether a document of HAL is the review report of a paper
 */
final class ExistingReportCheck
{
    private const string PREFIX = '/^(?:open )?review of /';

    /**
     * @param list<string> $paperTitles title of the paper in each language
     * @return list<ExistingReportIssue> empty when it is
     */
    public static function issues(ReportRecord $record, array $paperTitles): array
    {
        $title = self::comparable($record->title);
        $reviewed = (string)preg_replace(self::PREFIX, '', $title);
        $isTitled = $reviewed !== $title && in_array($reviewed, array_map(self::comparable(...), $paperTitles), true);

        return array_values(array_filter([
            $isTitled ? null : ExistingReportIssue::OtherTitle,
            $record->isOtherPublication() ? null : ExistingReportIssue::OtherType,
            $record->hasFile ? null : ExistingReportIssue::NoFile,
        ]));
    }

    /**
     * The title without its quotes, whatever the case and the spaces
     */
    private static function comparable(string $title): string
    {
        $text = html_entity_decode($title, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = (string)preg_replace('/[\p{Pi}\p{Pf}"\'`]+/u', ' ', $text);

        return trim((string)preg_replace('/\s+/u', ' ', mb_strtolower($text)));
    }
}
