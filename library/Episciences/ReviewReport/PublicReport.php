<?php

declare(strict_types=1);

namespace Episciences\ReviewReport;

use Episciences_Repositories;

/**
 * What everyone may read about a review report: neither its internal statuses, nor the comments of the moderators, nor
 * the name of a reviewer without their consent.
 */
final readonly class PublicReport
{
    /** Key of review_reports.metadata: false when the HAL document is a record without file */
    public const string HAS_FILE_KEY = 'hasFile';

    /**
     * @param string $titleLanguage ISO 639 code, empty when unknown
     * @param list<ReportAuthor> $authors
     * @param string $date Y-m-d
     * @param string|null $doi null until Crossref knows it
     * @param string|null $pdfUrl PDF online in HAL, null when the document has no file
     */
    private function __construct(
        public string $title,
        public string $titleLanguage,
        public array $authors,
        public ?Licence $licence,
        public string $date,
        public ?string $doi,
        public string $halId,
        public string $halUrl,
        public ?string $pdfUrl,
    ) {
    }

    /**
     * @return self|null null when the report is not online in HAL
     */
    public static function fromReport(ReviewReport $report): ?self
    {
        $document = $report->halDocument;

        if ($report->halStatus !== HalStatus::Online || $document === null) {
            return null;
        }

        $licence = $report->metadata['licence'] ?? null;
        $language = $report->metadata['titleLanguage'] ?? null;
        $pdfUrl = ($report->metadata[self::HAS_FILE_KEY] ?? true) === false
            ? ''
            : Episciences_Repositories::getPaperUrl(Episciences_Repositories::HAL_REPO_ID, $document->identifier, $document->version ?? 1);

        return new self(
            Text::clean($report->metadata['title'] ?? '', 1000),
            is_string($language) && preg_match('/^[a-z]{2,3}$/D', $language) === 1 ? $language : '',
            self::authors($report),
            is_string($licence) ? Licence::tryFrom($licence) : null,
            $report->reportDate,
            $report->doiStatus === DoiStatus::Public ? $report->doi : null,
            $document->toString(),
            ReportPanel::halUrl($document),
            $pdfUrl === '' ? null : $pdfUrl
        );
    }

    /**
     * @return list<ReportAuthor>
     */
    private static function authors(ReviewReport $report): array
    {
        $data = $report->metadata['authors'] ?? null;
        $authors = array_filter(is_array($data) ? array_map(ReportAuthor::tryFrom(...), $data) : []);
        $consenting = array_column(array_filter($report->consents, is_array(...)), 'name');

        return array_values(array_filter(
            $authors,
            static fn(ReportAuthor $author): bool => $author->role !== AuthorRole::Reviewer
                || in_array($author->fullName(), $consenting, true)
        ));
    }
}
