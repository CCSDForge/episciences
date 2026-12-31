<?php

declare(strict_types=1);

namespace unit\library\Episciences\paper;

use Episciences_Paper;
use Episciences_Review;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use Zend_Db_Adapter_Abstract;
use Zend_Db_Adapter_Pdo_Sqlite;
use Zend_Db_Table_Abstract;

/**
 * Previous versions of a paper, on an in-memory database: 1 (docid 10), 1.01 (11, temporary),
 * 1.02 (12, temporary), 2 (13).
 *
 * @covers Episciences_Paper::getPreviousVersions
 * @covers Episciences_Paper::getPreviousVersionsToJson
 */
final class PaperPreviousVersionsTest extends TestCase
{
    private const array VERSIONS = [
        10 => ['VERSION' => 1, 'REPOID' => 1, 'WHEN' => '2020-01-01 00:00:00'],
        11 => ['VERSION' => 1.01, 'REPOID' => 0, 'WHEN' => '2020-01-02 00:00:00'],
        12 => ['VERSION' => 1.02, 'REPOID' => 0, 'WHEN' => '2020-01-03 00:00:00'],
        13 => ['VERSION' => 2, 'REPOID' => 1, 'WHEN' => '2020-01-04 00:00:00'],
    ];

    private ?Zend_Db_Adapter_Abstract $previousAdapter = null;
    private ?Zend_Db_Adapter_Pdo_Sqlite $db = null;

    #[\Override]
    protected function setUp(): void
    {
        $this->previousAdapter = Zend_Db_Table_Abstract::getDefaultAdapter();
        $db = new Zend_Db_Adapter_Pdo_Sqlite(['dbname' => ':memory:']);
        $db->query(sprintf(
            'CREATE TABLE %s (DOCID INTEGER PRIMARY KEY, PAPERID INTEGER, VERSION REAL, REPOID INTEGER, `WHEN` TEXT)',
            $db->quoteIdentifier(T_PAPERS)
        ));

        foreach (self::VERSIONS as $docId => $version) {
            $db->insert(T_PAPERS, ['DOCID' => $docId, 'PAPERID' => 10] + $version);
        }

        Zend_Db_Table_Abstract::setDefaultAdapter($db);
        $this->db = $db;
    }

    #[\Override]
    protected function tearDown(): void
    {
        Zend_Db_Table_Abstract::setDefaultAdapter($this->previousAdapter);
    }

    public function testEachFilterHasItsOwnListWhateverTheOrderOfTheCalls(): void
    {
        $paper = $this->version(13);

        // toJson(): the XML export asks for the versions without the temporary ones first
        self::assertSame([10], $this->docIds($paper->getPreviousVersions(false, false)));
        self::assertSame([12, 11, 10], $this->docIds($paper->getPreviousVersions()));
        self::assertSame([10], $this->docIds($paper->getPreviousVersions(false, false)));
    }

    public function testSecondTemporaryVersionListsTheFirstOne(): void
    {
        $paper = $this->version(12);
        $paper->getPreviousVersions(false, false);

        self::assertSame([11, 10], $this->docIds($paper->getPreviousVersions()));
    }

    public function testListWithTheCurrentVersionDoesNotReplaceThePreviousVersions(): void
    {
        $paper = $this->version(12);

        self::assertSame([12, 11, 10], $this->docIds($paper->getPreviousVersions(true)));
        self::assertSame([11, 10], $this->docIds($paper->getPreviousVersions()));
        self::assertSame([12, 11, 10], $this->docIds($paper->getPreviousVersions(true)));
    }

    public function testListIsReadOnceFromTheDatabase(): void
    {
        $paper = $this->version(13);
        $versions = $paper->getPreviousVersions();
        $this->db?->delete(T_PAPERS);

        self::assertSame($versions, $paper->getPreviousVersions());
    }

    /**
     * @dataProvider jsonVersionsProvider
     * @param list<int>|null $expected
     */
    public function testJsonOnlyListsTheRepositoryVersions(int $docId, ?array $expected): void
    {
        $paper = $this->version($docId);
        // whatever was read before
        $paper->getPreviousVersions();

        $journal = $this->createMock(Episciences_Review::class);
        $journal->method('getUrl')->willReturn('https://dev.example.org');

        $versions = (new ReflectionMethod(Episciences_Paper::class, 'getPreviousVersionsToJson'))->invoke($paper, $journal);

        self::assertSame(
            $expected,
            $versions === null ? null : array_map(static fn(array $v): int => $v['identifiers']['document_item_number'], $versions)
        );
    }

    /**
     * @return array<string, array{int, list<int>|null}>
     */
    public static function jsonVersionsProvider(): array
    {
        return [
            'first version' => [10, null],
            'second temporary version' => [12, [10]],
            'repository version after temporary ones' => [13, [10]],
        ];
    }

    public function testFirstVersionHasNoPreviousVersion(): void
    {
        self::assertNull($this->version(10)->getPreviousVersions());
        self::assertNull($this->version(10)->getPreviousVersions(true));
    }

    private function version(int $docId): Episciences_Paper
    {
        return new Episciences_Paper(['DOCID' => $docId, 'PAPERID' => 10] + self::VERSIONS[$docId]);
    }

    /**
     * @param array<int, Episciences_Paper>|null $versions
     * @return list<int>
     */
    private function docIds(?array $versions): array
    {
        return array_keys($versions ?? []);
    }
}
