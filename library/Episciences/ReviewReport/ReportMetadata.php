<?php

declare(strict_types=1);

namespace Episciences\ReviewReport;

/**
 * What HAL and Crossref are told about a review report. The title of the report is built from the one of the paper.
 */
final readonly class ReportMetadata
{
    /**
     * @param string $paperTitle title of the reviewed paper
     * @param string $paperTitleLanguage ISO 639-1 code
     * @param string $language language of the report, ISO 639-1 code
     * @param list<ReportAuthor> $authors
     * @param list<string> $domains HAL domain codes, the main one first
     * @param list<array{language: string, text: string}> $keywords
     * @param list<array{language: string, text: string}> $abstracts
     */
    public function __construct(
        public string $paperTitle,
        public string $paperTitleLanguage,
        public string $language,
        public array $authors,
        public array $domains,
        public Licence $licence = Licence::DEFAULT,
        public array $keywords = [],
        public array $abstracts = [],
    ) {
    }

    public function title(): string
    {
        return sprintf('Open Review of "%s"', $this->paperTitle);
    }

    /**
     * The same metadata with what the users may change in the form
     *
     * @param list<ReportAuthor> $authors
     * @param list<string> $domains
     */
    public function with(array $authors, array $domains, string $language, Licence $licence): self
    {
        return new self(
            $this->paperTitle,
            $this->paperTitleLanguage,
            $language,
            $authors,
            $domains,
            $licence,
            $this->keywords,
            $this->abstracts
        );
    }

    /**
     * @return array<string, mixed> stored in review_reports.metadata
     */
    public function toArray(): array
    {
        return [
            'title' => $this->title(),
            'titleLanguage' => $this->paperTitleLanguage,
            'language' => $this->language,
            'licence' => $this->licence->value,
            'domains' => $this->domains,
            'authors' => array_map(static fn(ReportAuthor $author): array => $author->toArray(), $this->authors),
        ];
    }
}
