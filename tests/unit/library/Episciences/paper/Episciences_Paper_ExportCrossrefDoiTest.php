<?php

declare(strict_types=1);

namespace unit\library\Episciences\paper;

use DOMDocument;
use DOMXPath;
use Episciences\Paper\Export;
use Episciences_Paper;
use Episciences_Review;
use Episciences_Review_DoiSettings;
use PHPUnit\Framework\TestCase;
use Zend_Registry;

/**
 * DOI written by Export::getCrossref() for a paper that has no DOI yet.
 *
 * The Solr indexing worker runs this export from the CLI, where RVCODE is not used:
 * the journal code must come from the journal itself.
 */
final class Episciences_Paper_ExportCrossrefDoiTest extends TestCase
{
    private const RVID = 999999991;
    private const REGISTRY_KEY = 'reviewSettings-' . self::RVID;

    protected function tearDown(): void
    {
        if (Zend_Registry::isRegistered(self::REGISTRY_KEY)) {
            $registry = Zend_Registry::getInstance();
            $registry->offsetUnset(self::REGISTRY_KEY);
        }
    }

    public function testPaperWithoutDoi_ExportedDoiCarriesTheJournalCode(): void
    {
        $doiSettings = new Episciences_Review_DoiSettings();
        $doiSettings->setDoiPrefix('10.46298');
        $doiSettings->setDoiFormat(Episciences_Review_DoiSettings::SETTING_DOI_DEFAULT_DOI_FORMAT);

        $journal = $this->createMock(Episciences_Review::class);
        $journal->method('getCode')->willReturn('testjournal');
        $journal->method('getDoiSettings')->willReturn($doiSettings);
        $journal->method('getUrl')->willReturn('https://testjournal.example.org');
        Zend_Registry::set(self::REGISTRY_KEY, $journal);

        $paper = $this->createMock(Episciences_Paper::class);
        $paper->method('getRvid')->willReturn(self::RVID);
        $paper->method('getPaperid')->willReturn(42);
        $paper->method('getDoi')->willReturn('');
        $paper->method('getMetadata')->willReturn([]);
        $paper->method('getMainPaperUrl')->willReturn('https://example.org/paper.pdf');

        $dom = new DOMDocument();
        self::assertTrue(@$dom->loadXML(Export::getCrossref($paper)), 'The Crossref export must be well-formed XML');

        $xpath = new DOMXPath($dom);
        $xpath->registerNamespace('c', 'http://www.crossref.org/schema/5.3.1');

        self::assertSame('10.46298/testjournal-42', $xpath->evaluate('string(//c:journal_article/c:doi_data/c:doi)'));
    }
}
