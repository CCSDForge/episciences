<?php

declare(strict_types=1);

namespace Episciences\ReviewReport;

use Closure;
use DateTimeImmutable;
use DOMDocument;
use Episciences_Review;
use InvalidArgumentException;
use RuntimeException;
use Zend_View;

/**
 * Crossref deposit (schema 5.3.1) of the DOI of a review report: a peer review of the DOI of the paper
 */
final readonly class CrossrefExporter
{
    private const string TEMPLATE = 'export/crossref-peer-review.phtml';
    private const string SCRIPT_PATH = '/modules/journal/views/scripts';
    private const int MAX_NAME_LENGTH = 60;
    private const int MAX_INSTITUTION_LENGTH = 1024;

    /** @var Closure(): DateTimeImmutable */
    private Closure $clock;

    /**
     * @param (Closure(): DateTimeImmutable)|null $clock
     */
    public function __construct(private string $depositorEmail, ?Closure $clock = null)
    {
        $this->clock = $clock ?? static fn(): DateTimeImmutable => new DateTimeImmutable();
    }

    /**
     * @param string $paperDoi DOI of the reviewed paper
     * @throws InvalidArgumentException when the report cannot be declared
     * @throws RuntimeException when the XML is not well-formed
     */
    public function export(ReviewReport $report, Episciences_Review $journal, string $paperDoi): string
    {
        $public = PublicReport::fromReport($report);
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $report->reportDate);

        if ($public === null) {
            throw new InvalidArgumentException('the report is not online in HAL');
        }

        if ($public->title === '' || $date === false) {
            throw new InvalidArgumentException('the report has no title or no valid date');
        }

        $timestamp = ($this->clock)()->format('YmdHisv');
        $language = $report->metadata['language'] ?? null;

        $view = new Zend_View();
        $view->setScriptPath(APPLICATION_PATH . self::SCRIPT_PATH);

        return self::formatXml($view->partial(self::TEMPLATE, [
            'batchId' => sprintf('%s_review_%d_%s', DOMAIN, $report->paperId, $timestamp),
            'timestamp' => $timestamp,
            'depositorName' => DOMAIN,
            'depositorEmail' => $this->depositorEmail,
            'language' => is_string($language) && preg_match('/^[a-z]{2}$/D', $language) === 1 ? $language : null,
            'contributors' => array_map(self::contributor(...), $public->authors),
            'title' => $public->title,
            'date' => $date,
            'licence' => $public->licence?->value,
            'paperDoi' => $paperDoi,
            'doi' => $report->doi,
            'resource' => ReportUrl::absolute($journal->getCode(), $report->paperId),
        ]));
    }

    /**
     * @return array{role: string, given: string, family: string, orcid: string|null, institutions: list<array{name: string, ror: string|null}>}
     */
    private static function contributor(ReportAuthor $author): array
    {
        $institutions = array_map(static fn(Affiliation $affiliation): array => [
            'name' => mb_substr($affiliation->name, 0, self::MAX_INSTITUTION_LENGTH),
            'ror' => $affiliation->ror,
        ], $author->affiliations);

        return [
            'role' => $author->role->value,
            'given' => mb_substr($author->given, 0, self::MAX_NAME_LENGTH),
            'family' => mb_substr($author->family, 0, self::MAX_NAME_LENGTH),
            'orcid' => $author->orcid,
            // A structure of AuréHAL may have been stored without its name
            'institutions' => array_values(array_filter($institutions, static fn(array $institution): bool => $institution['name'] !== '')),
        ];
    }

    private static function formatXml(string $xml): string
    {
        $dom = new DOMDocument('1.0', 'UTF-8');
        $dom->preserveWhiteSpace = false;
        $dom->formatOutput = true;

        $previous = libxml_use_internal_errors(true);
        $isLoaded = $dom->loadXML(trim($xml));
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $output = $isLoaded ? $dom->saveXML() : false;

        return $output === false ? throw new RuntimeException('the Crossref XML is not well-formed') : $output;
    }
}
