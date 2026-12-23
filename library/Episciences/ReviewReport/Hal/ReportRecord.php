<?php

declare(strict_types=1);

namespace Episciences\ReviewReport\Hal;

use DateTimeImmutable;
use DOMDocument;
use DOMXPath;
use Episciences\Hal\Sword\HalId;
use Episciences\ReviewReport\Licence;
use Episciences\ReviewReport\PublicReport;
use Episciences\ReviewReport\ReportAuthor;
use Episciences\ReviewReport\ReportMetadata;

/**
 * Review report that is already online in HAL, read from its HAL record (TEI)
 */
final readonly class ReportRecord
{
    private const string TEI_NAMESPACE = 'http://www.tei-c.org/ns/1.0';
    private const string RECORD = '//tei:TEI/tei:text/tei:body/tei:listBibl/tei:biblFull[1]';
    private const string EDITION = self::RECORD . '/tei:editionStmt/tei:edition[@type="current"]';
    private const string TYPE_OTHER = 'OTHER';

    /**
     * @param HalId $document with its version
     * @param string $titleLanguage ISO 639-1 code
     * @param string $type HAL type of document
     * @param string $date Y-m-d
     */
    private function __construct(
        public HalId $document,
        public string $title,
        public string $titleLanguage,
        public string $type,
        public bool $hasFile,
        public string $date,
        private ReportMetadata $metadata,
        private ?Licence $licence,
    ) {
    }

    /**
     * @return self|null null when the record lacks its identifier, title, authors or date
     */
    public static function fromTei(string $tei): ?self
    {
        $metadata = ArticleTeiReader::read($tei);

        if ($metadata === null) {
            return null;
        }

        $document = new DOMDocument();
        $document->loadXML($tei, LIBXML_NONET);
        $xpath = new DOMXPath($document);
        $xpath->registerNamespace('tei', self::TEI_NAMESPACE);

        $halId = HalId::tryParse(self::text($xpath, self::RECORD . '/tei:publicationStmt/tei:idno[@type="halId"]'));
        $version = (int)ltrim(self::text($xpath, self::EDITION . '/@n'), 'v');
        $date = self::date($xpath);

        if ($halId === null || $version < 1 || $date === null) {
            return null;
        }

        return new self(
            $halId->withVersion($version),
            $metadata->paperTitle,
            $metadata->paperTitleLanguage,
            self::text($xpath, self::RECORD . '//tei:classCode[@scheme="halTypology"]/@n'),
            self::text($xpath, self::EDITION . '/tei:ref[@type="file"]/@target') !== '',
            $date,
            $metadata,
            Licence::tryFrom(str_replace('http://', 'https://', self::text($xpath, self::RECORD . '/tei:publicationStmt/tei:availability/tei:licence/@target')))
        );
    }

    public function isOtherPublication(): bool
    {
        return $this->type === self::TYPE_OTHER;
    }

    /**
     * HAL does not tell the part each person took
     *
     * @return list<ReportAuthor>
     */
    public function authors(): array
    {
        return $this->metadata->authors;
    }

    /**
     * @param list<ReportAuthor> $authors
     * @return array<string, mixed> stored in review_reports.metadata
     */
    public function toArray(array $authors): array
    {
        return [
            // The report has its own title: it is not built from the one of the paper
            'title' => $this->title,
            'licence' => $this->licence?->value,
            PublicReport::HAS_FILE_KEY => $this->hasFile,
        ] + $this->metadata->with($authors, $this->metadata->domains, $this->metadata->language, Licence::DEFAULT)->toArray();
    }

    /**
     * HAL accepts a year or a month as the date of the report: the day it was put online is then used
     */
    private static function date(DOMXPath $xpath): ?string
    {
        foreach (['whenProduced', 'whenReleased', 'whenSubmitted'] as $type) {
            $value = substr(self::text($xpath, self::EDITION . sprintf('/tei:date[@type="%s"]', $type)), 0, 10);
            $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);

            if ($date !== false && $date->format('Y-m-d') === $value) {
                return $value;
            }
        }

        return null;
    }

    private static function text(DOMXPath $xpath, string $expression): string
    {
        $value = $xpath->evaluate(sprintf('string(%s)', $expression));

        return is_string($value) ? trim($value) : '';
    }
}
