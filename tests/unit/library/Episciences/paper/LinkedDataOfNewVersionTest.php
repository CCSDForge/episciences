<?php

declare(strict_types=1);

namespace unit\library\Episciences\paper;

use Episciences_Paper;
use Episciences_Paper_DatasetsManager;
use PHPUnit\Framework\TestCase;
use Zend_Db_Adapter_Abstract;
use Zend_Db_Adapter_Pdo_Sqlite;
use Zend_Db_Expr;
use Zend_Db_Table_Abstract;

/**
 * Linked data copied to a new version (docid 13) of a paper whose versions 1 (docid 10) and 2 (docid 12) have their own.
 *
 * @covers Episciences_Paper_DatasetsManager::updateAllByDocId
 */
final class LinkedDataOfNewVersionTest extends TestCase
{
    private const string FIRST_VERSION_DATE = '2020-01-01 00:00:00';
    private const string PREVIOUS_VERSION_DATE = '2020-01-02 00:00:00';
    private const string NEW_VERSION_DATE = '2020-01-03 00:00:00';

    private ?Zend_Db_Adapter_Abstract $previousAdapter = null;
    private ?Zend_Db_Adapter_Pdo_Sqlite $db = null;

    #[\Override]
    protected function setUp(): void
    {
        $this->previousAdapter = Zend_Db_Table_Abstract::getDefaultAdapter();
        $db = new class(['dbname' => ':memory:']) extends Zend_Db_Adapter_Pdo_Sqlite {
            /**
             * INSERT IGNORE is written INSERT OR IGNORE in SQLite
             * @param string|\Zend_Db_Select $sql
             * @param array<int|string, mixed> $bind
             */
            #[\Override]
            public function query($sql, $bind = [])
            {
                return parent::query(is_string($sql) ? str_replace('INSERT IGNORE', 'INSERT OR IGNORE', $sql) : $sql, $bind);
            }
        };
        $db->getConnection()->sqliteCreateFunction('NOW', static fn(): string => self::NEW_VERSION_DATE);
        $db->query(sprintf(
            'CREATE TABLE %s (DOCID INTEGER PRIMARY KEY, PAPERID INTEGER, VERSION REAL, REPOID INTEGER, `WHEN` TEXT)',
            $db->quoteIdentifier(T_PAPERS)
        ));
        $db->query(sprintf(
            'CREATE TABLE %s (id INTEGER PRIMARY KEY, doc_id INTEGER, code TEXT, name TEXT, value TEXT, link TEXT,'
            . ' source_id INTEGER, relationship TEXT, id_paper_datasets_meta INTEGER,'
            . ' UNIQUE (doc_id, code, name, value, source_id))',
            $db->quoteIdentifier(T_PAPER_DATASETS)
        ));
        Zend_Db_Table_Abstract::setDefaultAdapter($db);
        $this->db = $db;

        $this->insertVersion(10, 1, self::FIRST_VERSION_DATE);
        $this->insertVersion(12, 2, self::PREVIOUS_VERSION_DATE);
        $this->insertVersion(13, 3, self::NEW_VERSION_DATE);
        $this->insertLinkedData(10, 'https://example.org/first');
        $this->insertLinkedData(12, 'https://example.org/previous');
    }

    #[\Override]
    protected function tearDown(): void
    {
        Zend_Db_Table_Abstract::setDefaultAdapter($this->previousAdapter);
    }

    /**
     * @dataProvider newVersionDateProvider
     */
    public function testCopiesTheLinkedDataOfThePreviousVersion(string|Zend_Db_Expr $date): void
    {
        Episciences_Paper_DatasetsManager::updateAllByDocId($this->newVersion($date));

        self::assertSame(['https://example.org/previous'], $this->linkedValues(13));
        self::assertSame(['https://example.org/previous'], $this->linkedValues(12));
    }

    /**
     * @return array<string, array{string|Zend_Db_Expr}>
     */
    public static function newVersionDateProvider(): array
    {
        return [
            'date of the version it was copied from' => [self::PREVIOUS_VERSION_DATE],
            'its own date, set by setWhen()' => [new Zend_Db_Expr('NOW()')],
        ];
    }

    public function testDoesNotDuplicateTheLinkedDataAlreadyStored(): void
    {
        $this->insertLinkedData(13, 'https://example.org/previous');

        Episciences_Paper_DatasetsManager::updateAllByDocId($this->newVersion(new Zend_Db_Expr('NOW()')));

        self::assertSame(['https://example.org/previous'], $this->linkedValues(13));
    }

    public function testCopiesNothingWhenThePreviousVersionHasNoLinkedData(): void
    {
        $this->db?->delete(T_PAPER_DATASETS, 'doc_id = 12');

        Episciences_Paper_DatasetsManager::updateAllByDocId($this->newVersion(new Zend_Db_Expr('NOW()')));

        self::assertSame([], $this->linkedValues(13));
    }

    private function newVersion(string|Zend_Db_Expr $date): Episciences_Paper
    {
        $paper = new Episciences_Paper(['DOCID' => 13, 'PAPERID' => 10, 'VERSION' => 3, 'REPOID' => 1]);
        $paper->setWhen($date);

        return $paper;
    }

    private function insertVersion(int $docId, int $version, string $date): void
    {
        $this->db?->insert(T_PAPERS, ['DOCID' => $docId, 'PAPERID' => 10, 'VERSION' => $version, 'REPOID' => 1, 'WHEN' => $date]);
    }

    private function insertLinkedData(int $docId, string $value): void
    {
        $this->db?->insert(T_PAPER_DATASETS, [
            'doc_id' => $docId,
            'code' => 'url',
            'name' => 'url',
            'value' => $value,
            'link' => 'url',
            'source_id' => 1,
            'relationship' => 'references',
        ]);
    }

    /**
     * @return list<string>
     */
    private function linkedValues(int $docId): array
    {
        return array_column(Episciences_Paper_DatasetsManager::getByDocId($docId), 'value');
    }
}
