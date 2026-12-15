<?php
declare(strict_types=1);

namespace unit\library\Episciences\Paper\Citations;

use Episciences_Paper;
use Episciences_Paper_Citations_EnrichmentService;
use Episciences_Repositories;
use PHPUnit\Framework\TestCase;
use Zend_Db_Adapter_Abstract;
use Zend_Db_Table_Abstract;

/**
 * storedEntryCount() reads the "Cited by" list stored for a paper. Every row is written in a
 * transaction rolled back after each test.
 */
final class EnrichmentServiceStoredEntryCountTest extends TestCase
{
    private const string DATE = '2026-01-01 00:00:00';

    private ?Zend_Db_Adapter_Abstract $db = null;

    protected function setUp(): void
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        if (!$db instanceof Zend_Db_Adapter_Abstract) {
            self::markTestSkipped('No database adapter available.');
        }
        $this->db = $db;
        $this->db->beginTransaction();
    }

    protected function tearDown(): void
    {
        $this->db?->rollBack();
    }

    public function testNoStoredList_ReturnsZero(): void
    {
        self::assertSame(0, Episciences_Paper_Citations_EnrichmentService::storedEntryCount($this->insertPaper()));
    }

    public function testInvalidDocId_ReturnsZero(): void
    {
        self::assertSame(0, Episciences_Paper_Citations_EnrichmentService::storedEntryCount(0));
    }

    public function testStoredList_ReturnsItsEntryCount(): void
    {
        $docId = $this->insertPaper();
        // Stored as persist() writes it (JSON_FORCE_OBJECT)
        $this->insertCitations($docId, $this->openCitationsSourceId(), '{"0":{"doi":"10.1/a"},"1":{"doi":"10.1/b"},"2":{"doi":"10.1/c"}}');

        self::assertSame(3, Episciences_Paper_Citations_EnrichmentService::storedEntryCount($docId));
    }

    public function testListOfAnotherSource_NotCounted(): void
    {
        $docId = $this->insertPaper();
        $this->insertCitations($docId, $this->insertOtherSource(), '{"0":{"doi":"10.1/a"},"1":{"doi":"10.1/b"}}');

        self::assertSame(0, Episciences_Paper_Citations_EnrichmentService::storedEntryCount($docId));
    }

    public function testOnlyTheOpenCitationsListIsCounted(): void
    {
        $docId = $this->insertPaper();
        $this->insertCitations($docId, $this->insertOtherSource(), '{"0":{"doi":"10.1/a"},"1":{"doi":"10.1/b"}}');
        $this->insertCitations($docId, $this->openCitationsSourceId(), '{"0":{"doi":"10.1/c"}}');

        self::assertSame(1, Episciences_Paper_Citations_EnrichmentService::storedEntryCount($docId));
    }

    public function testInvalidJson_ReturnsZero(): void
    {
        $docId = $this->insertPaper();
        $this->insertCitations($docId, $this->openCitationsSourceId(), 'not json');

        self::assertSame(0, Episciences_Paper_Citations_EnrichmentService::storedEntryCount($docId));
    }

    private function insertPaper(): int
    {
        $this->db()->insert(T_PAPERS, [
            'PAPERID' => 0,
            'RVID' => RVID,
            'UID' => 1,
            'STATUS' => Episciences_Paper::STATUS_PUBLISHED,
            'IDENTIFIER' => 'stored-entry-count-test',
            'VERSION' => 1,
            'REPOID' => 1,
            'RECORD' => '<record/>',
            'WHEN' => self::DATE,
            'SUBMISSION_DATE' => self::DATE,
        ]);

        return (int) $this->db()->lastInsertId();
    }

    private function insertCitations(int $docId, int $sourceId, string $json): void
    {
        $this->db()->insert(T_PAPER_CITATIONS, ['docid' => $docId, 'citation' => $json, 'source_id' => $sourceId]);
    }

    /**
     * The OpenCitations metadata source, created when the test database lacks it.
     */
    private function openCitationsSourceId(): int
    {
        $id = (int) Episciences_Repositories::OPENCITATIONS_ID;
        $exists = $this->db()->fetchOne($this->db()->select()->from(T_PAPER_METADATA_SOURCES, ['COUNT(*)'])->where('id = ?', $id));
        if ((int) $exists === 0) {
            $this->insertSource('opencitations-stored-entry-count-test', $id);
        }

        return $id;
    }

    private function insertOtherSource(): int
    {
        return $this->insertSource('other-stored-entry-count-test');
    }

    private function insertSource(string $name, ?int $id = null): int
    {
        $row = ['name' => $name, 'type' => 'metadataRepository', 'doi_prefix' => '', 'api_url' => '', 'doc_url' => '', 'paper_url' => ''];
        if ($id !== null) {
            $row['id'] = $id;
        }
        $this->db()->insert(T_PAPER_METADATA_SOURCES, $row);

        return $id ?? (int) $this->db()->lastInsertId();
    }

    private function db(): Zend_Db_Adapter_Abstract
    {
        self::assertNotNull($this->db);

        return $this->db;
    }
}
