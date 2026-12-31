<?php

declare(strict_types=1);

namespace unit\scripts;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use UpdatePapersDocumentCommand;
use Zend_Db_Adapter_Abstract;
use Zend_Db_Table_Abstract;

require_once __DIR__ . '/../../../scripts/UpdatePapersDocumentCommand.php';

/**
 * Pages of papers:update-document: every selected paper is read once, whatever the filter.
 * Rows are inserted in a transaction that is rolled back after each test.
 */
final class UpdatePapersDocumentPagingTest extends TestCase
{
    private const IDENTIFIER = 'update-papers-document-paging-test';
    private const FILTER = "IDENTIFIER = '" . self::IDENTIFIER . "'";
    private const OTHER_RVID = RVID + 1;

    private Zend_Db_Adapter_Abstract $db;
    private UpdatePapersDocumentCommand $command;

    protected function setUp(): void
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        if (!$db instanceof Zend_Db_Adapter_Abstract) {
            self::markTestSkipped('No database adapter available.');
        }
        $this->db = $db;
        $this->db->beginTransaction();
        $this->command = new UpdatePapersDocumentCommand();
    }

    protected function tearDown(): void
    {
        if (isset($this->db)) {
            $this->db->rollBack();
        }
    }

    /**
     * @return iterable<string, array{int, list<int>}>
     */
    public static function bufferProvider(): iterable
    {
        yield 'incomplete last page' => [2, [2, 2, 1]];
        yield 'one paper per page' => [1, [1, 1, 1, 1, 1]];
        yield 'single page' => [500, [5]];
        yield 'exact page' => [5, [5]];
    }

    /**
     * @param list<int> $expectedSizes
     */
    #[DataProvider('bufferProvider')]
    public function testEveryPaperIsReadOnceWhenTheFilterUsesTheUpdatedColumn(int $buffer, array $expectedSizes): void
    {
        $inserted = array_map(fn(): int => $this->insertPaper(), range(1, 5));
        $docIds = $this->findDocIds(self::FILTER . ' AND DOCUMENT IS NULL');

        $read = $sizes = [];
        foreach ($this->command->readPages($this->db, $docIds, $buffer) as $papers) {
            $sizes[] = count($papers);
            foreach ($papers as $paper) {
                $read[] = (int)$paper['DOCID'];
                // As the command does: the paper no longer matches the filter
                $this->db->update(T_PAPERS, ['DOCUMENT' => '{}'], ['DOCID = ?' => $paper['DOCID']]);
            }
        }

        self::assertSame($inserted, $read);
        self::assertSame($expectedSizes, $sizes);
    }

    public function testPapersAreGroupedByJournalThenSortedByDocId(): void
    {
        $other = $this->insertPaper(self::OTHER_RVID);
        $first = $this->insertPaper();
        $second = $this->insertPaper();

        self::assertSame([$first, $second, $other], $this->findDocIds(self::FILTER));
    }

    public function testAPageIsReadWhenItIsProcessed(): void
    {
        $first = $this->insertPaper();
        $second = $this->insertPaper();
        $pages = $this->command->readPages($this->db, [$first, $second], 1);

        self::assertSame(1, $pages->key());
        $this->db->update(T_PAPERS, ['RECORD' => '<record>updated</record>'], ['DOCID = ?' => $second]);
        $pages->next();

        self::assertSame(2, $pages->key());
        self::assertSame('<record>updated</record>', $pages->current()[0]['RECORD']);
    }

    public function testDocIdOptionSelectsASinglePaper(): void
    {
        $docId = $this->insertPaper();
        $this->insertPaper();

        self::assertSame([$docId], $this->command->findDocIds($this->db, ['docid' => (string)$docId, 'sqlwhere' => null]));
    }

    public function testNoPaperGivesNoPage(): void
    {
        $docIds = $this->findDocIds(self::FILTER);

        self::assertSame([], $docIds);
        self::assertSame([], iterator_to_array($this->command->readPages($this->db, $docIds, 2)));
    }

    /**
     * @return list<int>
     */
    private function findDocIds(string $filter): array
    {
        return $this->command->findDocIds($this->db, ['docid' => null, 'sqlwhere' => $filter]);
    }

    private function insertPaper(int $rvId = RVID): int
    {
        $this->db->insert(T_PAPERS, [
            'PAPERID' => 0,
            'RVID' => $rvId,
            'UID' => 4242,
            'STATUS' => 0,
            'IDENTIFIER' => self::IDENTIFIER,
            'VERSION' => 1,
            'REPOID' => 1,
            'RECORD' => '<record/>',
            'WHEN' => '2026-01-01 00:00:00',
            'SUBMISSION_DATE' => '2026-01-01 00:00:00',
        ]);

        return (int)$this->db->lastInsertId();
    }
}
