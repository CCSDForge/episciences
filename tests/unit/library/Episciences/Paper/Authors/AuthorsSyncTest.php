<?php

declare(strict_types=1);

namespace unit\library\Episciences\Paper\Authors;

use Episciences_Paper;
use Episciences_Paper_Authors;
use Episciences_Paper_Authors_EnrichmentService;
use Episciences_Paper_Authors_Repository;
use Episciences_Paper_Authors_ViewFormatter;
use Episciences_Submit;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use unit\modules\support\RecordingDbAdapter;
use Zend_Db_Adapter_Abstract;
use Zend_Db_Exception;
use Zend_Db_Statement_Exception;
use Zend_Db_Table_Abstract;

/**
 * Stored authors of a paper synchronized with its repository: one reference row (the latest version),
 * a row of its own for a former version only when the author list changed.
 */
final class AuthorsSyncTest extends TestCase
{
    private const int PAPERID = 10;
    private const int LATEST_DOCID = 12;
    private const int FORMER_DOCID = 11;
    private const int OLDEST_DOCID = 9;
    private const int REFERENCE_ID = 5;
    private const string ORCID = '0000-0002-1825-0097';

    private RecordingDbAdapter $db;
    private ?Zend_Db_Adapter_Abstract $previousAdapter = null;

    protected function setUp(): void
    {
        $adapter = Zend_Db_Table_Abstract::getDefaultAdapter();
        $this->previousAdapter = $adapter instanceof Zend_Db_Adapter_Abstract ? $adapter : null;
        $this->db = new RecordingDbAdapter();
        Zend_Db_Table_Abstract::setDefaultAdapter($this->db);
        Episciences_Paper_Authors_Repository::setCachePool(new ArrayAdapter());
        Episciences_Paper_Authors_EnrichmentService::resetCorrections();
    }

    protected function tearDown(): void
    {
        Zend_Db_Table_Abstract::setDefaultAdapter($this->previousAdapter);
        Episciences_Paper_Authors_Repository::setCachePool(new ArrayAdapter());
        Episciences_Paper_Authors_EnrichmentService::resetCorrections();
    }

    public function testSameAuthorsUpdateTheReferenceRowWithTheRepositoryNames(): void
    {
        $this->givenVersions(self::LATEST_DOCID, self::FORMER_DOCID);
        $this->givenRows([$this->referenceRow([
            ['fullname' => 'J Doe', 'given' => 'J', 'family' => 'Doe', 'orcid' => self::ORCID],
        ])]);

        Episciences_Paper_Authors_Repository::syncFromPaperOrFail($this->latestVersion(), [
            ['fullname' => 'Jane Doe', 'given' => 'Jane', 'family' => 'Doe'],
        ]);

        self::assertSame([], $this->insertQueries());
        $updates = $this->db->updates();
        self::assertCount(1, $updates);
        self::assertSame(self::REFERENCE_ID, $updates[0]['where']['idauthors = ?']);
        self::assertSame(
            [['fullname' => 'Jane Doe', 'given' => 'Jane', 'family' => 'Doe', 'orcid' => self::ORCID]],
            array_values(json_decode($updates[0]['values']['authors'], true, 512, JSON_THROW_ON_ERROR))
        );
        self::assertSame(
            ['Authors synchronized with the repository: J Doe -> Jane Doe'],
            Episciences_Paper_Authors_EnrichmentService::getCorrections()
        );
    }

    public function testChangedAuthorListKeepsTheFormerListForTheFormerVersionsWithoutRow(): void
    {
        $this->givenVersions(self::LATEST_DOCID, self::FORMER_DOCID, self::OLDEST_DOCID);
        $formerAuthors = [['fullname' => 'Ann Martin', 'family' => 'Martin', 'orcid' => self::ORCID]];
        $this->givenRows([
            $this->referenceRow($formerAuthors),
            ['idauthors' => 3, 'paperid' => self::PAPERID, 'docid' => self::OLDEST_DOCID, 'authors' => '{"0":{"fullname":"Old"}}'],
        ]);

        Episciences_Paper_Authors_Repository::syncFromPaperOrFail($this->latestVersion(), [
            ['fullname' => 'Ann Martin', 'family' => 'Martin'],
            ['fullname' => 'Bob Durand', 'family' => 'Durand'],
        ]);

        $inserts = $this->insertQueries();
        self::assertCount(1, $inserts);
        // Only the version without row of its own, with the former list
        self::assertStringContainsString('(`authors`,`paperid`,`docid`)', $inserts[0]);
        self::assertStringEndsWith(',' . self::PAPERID . ',' . self::FORMER_DOCID . ')', $inserts[0]);
        self::assertStringNotContainsString(',' . self::PAPERID . ',' . self::OLDEST_DOCID . ')', $inserts[0]);
        self::assertStringContainsString('Ann Martin', $inserts[0]);
        self::assertStringNotContainsString('Bob Durand', $inserts[0]);

        $reference = json_decode($this->db->updates()[0]['values']['authors'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(['Ann Martin', 'Bob Durand'], array_column($reference, 'fullname'));
        self::assertSame(self::ORCID, $reference[0]['orcid']);
    }

    public function testSwappedHomonymsKeepTheFormerListForTheFormerVersions(): void
    {
        $this->givenVersions(self::LATEST_DOCID, self::FORMER_DOCID);
        $this->givenRows([$this->referenceRow([
            ['fullname' => 'Wei Wang', 'given' => 'Wei', 'family' => 'Wang', 'orcid' => self::ORCID],
            ['fullname' => 'Li Wang', 'given' => 'Li', 'family' => 'Wang'],
        ])]);

        Episciences_Paper_Authors_Repository::syncFromPaperOrFail($this->latestVersion(), [
            ['fullname' => 'Li Wang', 'given' => 'Li', 'family' => 'Wang'],
            ['fullname' => 'Wei Wang', 'given' => 'Wei', 'family' => 'Wang'],
        ]);

        $inserts = $this->insertQueries();
        self::assertCount(1, $inserts, 'the former version keeps the former order');
        self::assertStringEndsWith(',' . self::PAPERID . ',' . self::FORMER_DOCID . ')', $inserts[0]);
        $weiWangPosition = strpos($inserts[0], 'Wei Wang');
        $liWangPosition = strpos($inserts[0], 'Li Wang');
        self::assertNotFalse($weiWangPosition);
        self::assertNotFalse($liWangPosition);
        self::assertLessThan($liWangPosition, $weiWangPosition, 'Wei Wang stays first in the former list');
        self::assertStringContainsString(self::ORCID, $inserts[0]);
        $reference = json_decode($this->db->updates()[0]['values']['authors'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(['Li Wang', 'Wei Wang'], array_column($reference, 'fullname'));
        self::assertArrayNotHasKey('orcid', $reference[0]);
        self::assertSame(self::ORCID, $reference[1]['orcid']);
    }

    public function testReferenceRowIsNotReplacedWhenTheVersionsCannotBeListed(): void
    {
        // The versions of the paper in its journal (keepRowForFormerVersions()) cannot be read
        $this->db->respondTo('/FROM `PAPERS`.*RVID/s', static function (): never {
            throw new Zend_Db_Statement_Exception('versions unavailable');
        });
        $this->givenVersions(self::LATEST_DOCID, self::FORMER_DOCID);
        $this->givenRows([$this->referenceRow([['fullname' => 'Ann Martin', 'family' => 'Martin']])]);

        try {
            Episciences_Paper_Authors_Repository::syncFromPaperOrFail($this->latestVersion(), [
                ['fullname' => 'Ann Martin', 'family' => 'Martin'],
                ['fullname' => 'Bob Durand', 'family' => 'Durand'],
            ]);
            self::fail('the failure is reported');
        } catch (Zend_Db_Statement_Exception) {
            self::assertSame([], $this->db->updates(), 'the reference row keeps the former list');
            self::assertSame([], $this->insertQueries());
            self::assertSame(['begin', 'rollback'], $this->db->transactions());
        }
    }

    public function testReferenceRowChangedMeanwhileIsNotOverwritten(): void
    {
        // Read again under lock: another synchronization wrote the reference row after it was first read
        $this->db->respondTo('/FOR UPDATE/', [['authors' => '{"0":{"fullname":"Written meanwhile"}}']]);
        $this->givenVersions(self::LATEST_DOCID, self::FORMER_DOCID);
        $this->givenRows([$this->referenceRow([['fullname' => 'A Martin', 'family' => 'Martin']])]);

        try {
            Episciences_Paper_Authors_Repository::syncFromPaperOrFail($this->latestVersion(), [
                ['fullname' => 'Ann Martin', 'family' => 'Martin'],
                ['fullname' => 'Bob Durand', 'family' => 'Durand'],
            ]);
            self::fail('reported as a failure, to be tried again');
        } catch (Zend_Db_Exception) {
            self::assertSame([], $this->db->updates());
            self::assertSame([], $this->insertQueries());
            self::assertSame(['begin', 'rollback'], $this->db->transactions());
        }
    }

    public function testPreviewOfAPaperWithoutRowAnnouncesTheInsertion(): void
    {
        $this->givenVersions(self::LATEST_DOCID);
        $this->givenRows([]);

        $authors = Episciences_Paper_Authors_Repository::previewSync($this->latestVersion(), [
            ['fullname' => 'Ann Martin', 'family' => 'Martin'],
        ]);

        self::assertSame([['fullname' => 'Ann Martin', 'family' => 'Martin']], $authors);
        self::assertSame(['Authors inserted from the repository: Ann Martin'], Episciences_Paper_Authors_EnrichmentService::getCorrections());
        self::assertSame([], $this->insertQueries(), 'nothing is written');
    }

    public function testNothingIsWrittenForAVersionThatIsNotTheLatest(): void
    {
        $this->givenVersions(self::LATEST_DOCID, self::FORMER_DOCID);
        $this->givenRows([$this->referenceRow([['fullname' => 'A Martin', 'family' => 'Martin']])]);
        $formerVersion = (new Episciences_Paper())->setPaperid(self::PAPERID)->setDocid(self::FORMER_DOCID);

        $affectedRows = Episciences_Paper_Authors_Repository::syncFromPaperOrFail($formerVersion, [
            ['fullname' => 'Other Person', 'family' => 'Person'],
        ]);

        self::assertSame(0, $affectedRows);
        self::assertSame([], $this->db->updates());
        self::assertSame([], $this->insertQueries());
    }

    public function testUnchangedAuthorsAreNotWritten(): void
    {
        $this->givenVersions(self::LATEST_DOCID);
        $authors = [['fullname' => 'Jane Doe', 'given' => 'Jane', 'family' => 'Doe', 'orcid' => self::ORCID]];
        $this->givenRows([$this->referenceRow($authors)]);

        $affectedRows = Episciences_Paper_Authors_Repository::syncFromPaperOrFail($this->latestVersion(), [
            ['family' => 'Doe', 'given' => 'Jane', 'fullname' => 'Jane Doe'],
        ]);

        self::assertSame(0, $affectedRows);
        self::assertSame([], $this->db->updates());
    }

    public function testOrcidConflictIsReportedAndTheStoredOrcidIsKept(): void
    {
        $this->givenVersions(self::LATEST_DOCID);
        $this->givenRows([$this->referenceRow([['fullname' => 'Jane Doe', 'family' => 'Doe', 'orcid' => self::ORCID]])]);

        $affectedRows = Episciences_Paper_Authors_Repository::syncFromPaperOrFail($this->latestVersion(), [
            ['fullname' => 'Jane Doe', 'family' => 'Doe', 'orcid' => '0000-0001-5109-3700'],
        ]);

        self::assertSame(0, $affectedRows);
        self::assertSame([], $this->db->updates());
        self::assertSame(
            ['ORCID conflict: Jane Doe: stored ORCID ' . self::ORCID . ' kept, the repository gives 0000-0001-5109-3700'],
            Episciences_Paper_Authors_EnrichmentService::getCorrections()
        );
    }

    public function testRepositoryWithoutAuthorLeavesTheStoredAuthors(): void
    {
        $this->givenVersions(self::LATEST_DOCID);
        $this->givenRows([$this->referenceRow([['fullname' => 'Jane Doe', 'family' => 'Doe']])]);

        self::assertSame(0, Episciences_Paper_Authors_Repository::syncFromPaperOrFail($this->latestVersion(), []));
        self::assertSame([], $this->db->updates());
    }

    public function testFirstAuthorsOfAPaperAreInsertedAsItsReferenceRow(): void
    {
        $this->givenVersions(self::LATEST_DOCID);

        Episciences_Paper_Authors_Repository::syncFromPaperOrFail($this->latestVersion(), [
            ['fullname' => 'Jane Doe', 'family' => 'Doe'],
        ]);

        $inserts = $this->insertQueries();
        self::assertCount(1, $inserts);
        self::assertStringContainsString('(`authors`,`paperid`)', $inserts[0]);
        self::assertStringContainsString('Jane Doe', $inserts[0]);
    }

    public function testContributorsOfTheRepositoryAreSynchronizedInsteadOfOverwritten(): void
    {
        $this->givenVersions(self::LATEST_DOCID);
        $this->givenRows([$this->referenceRow([['fullname' => 'A Martin', 'family' => 'Martin', 'orcid' => self::ORCID]])]);

        Episciences_Submit::storeEnrichmentOrFail($this->latestVersion(), [
            'authors' => [['fullname' => 'Ann Martin', 'given' => 'Ann', 'family' => 'Martin']],
        ]);

        $reference = json_decode($this->db->updates()[0]['values']['authors'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('Ann Martin', $reference[0]['fullname']);
        // Added by hand: kept
        self::assertSame(self::ORCID, $reference[0]['orcid']);
    }

    public function testUpdateWithoutRowIdChangesTheReferenceRowOnly(): void
    {
        Episciences_Paper_Authors_Repository::update(new Episciences_Paper_Authors(['authors' => '{}', 'paperId' => self::PAPERID]));

        self::assertSame(['docid IS NULL', 'paperid = ?' => self::PAPERID], $this->db->updates()[0]['where']);
    }

    public function testEachVersionReadsItsOwnRowOrTheReferenceRow(): void
    {
        $this->givenRows([
            $this->referenceRow([['fullname' => 'Jane Doe', 'family' => 'Doe']]),
            ['idauthors' => 3, 'paperid' => self::PAPERID, 'docid' => self::FORMER_DOCID, 'authors' => '{"0":{"fullname":"J Doe","family":"Doe"}}'],
        ]);

        self::assertSame([self::REFERENCE_ID], array_keys(Episciences_Paper_Authors_Repository::getAuthorByPaperId(self::PAPERID)));
        self::assertSame('Jane Doe', Episciences_Paper_Authors_Repository::getDecodedAuthors(self::PAPERID)[0]['fullname']);
        self::assertSame('Jane Doe', Episciences_Paper_Authors_Repository::getDecodedAuthors(self::PAPERID, self::LATEST_DOCID)[0]['fullname']);
        self::assertSame('J Doe', Episciences_Paper_Authors_Repository::getDecodedAuthors(self::PAPERID, self::FORMER_DOCID)[0]['fullname']);
        self::assertTrue(Episciences_Paper_Authors_Repository::hasOwnRowForVersion(self::PAPERID, self::FORMER_DOCID));
        self::assertFalse(Episciences_Paper_Authors_Repository::hasOwnRowForVersion(self::PAPERID, self::LATEST_DOCID));

        $view = Episciences_Paper_Authors_ViewFormatter::formatAuthorEnrichmentForViewByPaper(self::PAPERID, self::FORMER_DOCID);
        self::assertSame('J Doe', $view['authorsList']);
    }

    public function testAFormerVersionWithItsOwnAuthorsCannotChangeTheAuthorsOfTheLatestOne(): void
    {
        $this->givenRows([
            $this->referenceRow([['fullname' => 'Jane Doe']]),
            ['idauthors' => 3, 'paperid' => self::PAPERID, 'docid' => self::FORMER_DOCID, 'authors' => '{"0":{"fullname":"Other"}}'],
        ]);
        $formerVersion = (new Episciences_Paper())
            ->setPaperid(self::PAPERID)
            ->setDocid(self::FORMER_DOCID)
            ->setStatus(Episciences_Paper::STATUS_OBSOLETE);

        self::assertFalse($formerVersion->isAllowedToEditAuthorsOfLatestVersion());
    }

    private function latestVersion(): Episciences_Paper
    {
        return (new Episciences_Paper())->setPaperid(self::PAPERID)->setDocid(self::LATEST_DOCID);
    }

    /**
     * Versions of the paper, the latest first (Episciences_Paper::getLatestVersionId() orders by date)
     */
    private function givenVersions(int ...$docIds): void
    {
        $this->db->respondTo('/FROM `PAPERS`/', array_map(static fn(int $docId): array => ['DOCID' => (string)$docId], $docIds));
    }

    /**
     * @param list<array<string, mixed>> $rows
     */
    private function givenRows(array $rows): void
    {
        $this->db->respondTo('/FROM `' . T_PAPER_AUTHORS . '`/', $rows);
    }

    /**
     * @param list<array<string, mixed>> $authors
     * @return array<string, mixed>
     */
    private function referenceRow(array $authors): array
    {
        return [
            'idauthors' => self::REFERENCE_ID,
            'paperid' => self::PAPERID,
            'docid' => null,
            'authors' => json_encode($authors, JSON_FORCE_OBJECT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        ];
    }

    /**
     * @return list<string>
     */
    private function insertQueries(): array
    {
        return array_values(array_filter(
            array_column($this->db->queries(), 'sql'),
            static fn(string $sql): bool => str_starts_with($sql, 'INSERT INTO')
        ));
    }
}
