<?php

declare(strict_types=1);

namespace unit\library\Episciences\Crossref;

use Episciences_Paper;
use Episciences_Paper_DoiQueue;
use Episciences_Review;
use Episciences_Review_DoiSettings;

/**
 * Builders shared by the Crossref deposit tests: a journal registering its DOIs with
 * Crossref, its published paper and a deposit XML that matches them.
 */
final class CrossrefTestFixtures
{
    public const RVID = 7;
    public const RVCODE = 'jtest';
    public const PAPER_ID = 42;
    public const DOC_ID = 100;
    public const PREFIX = '10.12345';
    public const DOI = '10.12345/jtest.42';

    public static function journal(
        string $prefix = self::PREFIX,
        string $agency = 'crossref',
        string $assignMode = Episciences_Review_DoiSettings::DOI_ASSIGN_MODE_AUTO
    ): Episciences_Review {
        $settings = new Episciences_Review_DoiSettings();
        $settings->setDoiPrefix($prefix);
        $settings->setDoiRegistrationAgency($agency);
        $settings->setDoiAssignMode($assignMode);

        $journal = new Episciences_Review();
        $journal->setRvid(self::RVID);
        $journal->setCode(self::RVCODE);
        $journal->setDoiSettings($settings);

        return $journal;
    }

    public static function publishedPaper(string $doi = self::DOI): Episciences_Paper
    {
        $paper = new Episciences_Paper();
        $paper->setPaperid(self::PAPER_ID);
        $paper->setDocid(self::DOC_ID);
        $paper->setRvid(self::RVID);
        $paper->setStatus(Episciences_Paper::STATUS_PUBLISHED);
        $paper->setDoi($doi);
        $paper->setPublication_date('2026-01-15 10:00:00');

        return $paper;
    }

    public static function doiQueue(string $status): Episciences_Paper_DoiQueue
    {
        return new Episciences_Paper_DoiQueue([
            'id_doi_queue' => 1,
            'paperid' => self::PAPER_ID,
            'doi_status' => $status,
        ]);
    }

    public static function landingPage(): string
    {
        return self::journal()->getUrl() . '/' . self::PAPER_ID;
    }

    /**
     * @param list<string> $articleDois one journal_article per DOI
     */
    public static function depositXml(array $articleDois = [self::DOI], ?string $resource = null, string $timestamp = '20260115100000000'): string
    {
        $resource ??= self::landingPage();
        $articles = '';
        foreach ($articleDois as $doi) {
            $articles .= '<journal_article publication_type="full_text"><titles><title>T</title></titles>'
                . '<doi_data><doi>' . htmlspecialchars($doi, ENT_XML1) . '</doi>'
                . '<resource>' . htmlspecialchars($resource, ENT_XML1) . '</resource>'
                . '<collection property="text-mining"><item><resource mime_type="application/pdf">https://example.org/file.pdf</resource></item></collection>'
                . '</doi_data>'
                . '<citation_list><citation key="ref1"><doi>10.9999/cited</doi></citation></citation_list>'
                . '</journal_article>';
        }

        return '<?xml version="1.0" encoding="UTF-8"?>'
            . '<doi_batch xmlns="http://www.crossref.org/schema/5.3.1" version="5.3.1">'
            . '<head><doi_batch_id>test_42_' . $timestamp . '</doi_batch_id><timestamp>' . $timestamp . '</timestamp></head>'
            . '<body><journal><journal_metadata><full_title>J</full_title>'
            . '<doi_data><doi>10.12345/journal</doi><resource>https://jtest.example.org</resource></doi_data>'
            . '</journal_metadata>' . $articles . '</journal></body></doi_batch>';
    }
}
