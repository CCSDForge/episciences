<?php

declare(strict_types=1);

namespace integration\library\Episciences\Tca;

use Episciences\Tca\Repository\SubmissionRepository;
use Episciences\Tca\Repository\WebhookEventRepository;
use unit\library\Episciences\Tca\Repository\TcaRepositoryTestCase;
use unit\library\Episciences\Tca\Repository\TcaTestDatabase;
use Zend_Db_Adapter_Abstract;
use Zend_Db_Adapter_Pdo_Mysql;
use Zend_Db_Exception;
use Zend_Db_Table_Abstract;

/**
 * The repository scenarios on the application MySQL database (in CI: test_episciences, loaded from
 * tests/fixtures/schema-episciences.sql), where SQLite is lenient: JSON column, unique generated column, strict SQL
 * mode, the retention query joining PAPERS.
 *
 * Every test runs in a transaction rolled back afterwards, and only uses DOCIDs above TcaRepositoryTestCase::ID_OFFSET.
 * Skipped without a MySQL database holding the Turnitin tables.
 *
 * @coversNothing
 */
final class MysqlTcaRepositoryTest extends TcaRepositoryTestCase
{
    protected function createAdapter(): Zend_Db_Adapter_Abstract
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();

        if (!$db instanceof Zend_Db_Adapter_Pdo_Mysql) {
            self::markTestSkipped('No MySQL database adapter available.');
        }

        if (array_diff([SubmissionRepository::TABLE, WebhookEventRepository::TABLE], $db->listTables()) !== []) {
            self::markTestSkipped('The Turnitin tables are missing: apply src/mysql/2026-11-24-tca-submissions.sql.');
        }

        $db->beginTransaction();

        return $db;
    }

    protected function tearDown(): void
    {
        $this->db()->rollBack();
    }

    protected function insertPaper(int $docId, int $paperId, int $status, ?string $publicationDate): void
    {
        $this->db()->insert('PAPERS', [
            'DOCID' => $docId,
            'PAPERID' => $paperId,
            'RVID' => 1,
            'UID' => 1,
            'IDENTIFIER' => 'tca-test-' . $docId,
            'REPOID' => 0,
            'RECORD' => '',
            'STATUS' => $status,
            'WHEN' => '2020-01-01 00:00:00',
            'SUBMISSION_DATE' => '2020-01-01 00:00:00',
            'PUBLICATION_DATE' => $publicationDate,
        ]);
    }

    public function testATurnitinIdBelongsToOneCheckOnly(): void
    {
        $first = $this->create(1)->id;
        $second = $this->create(2)->id;
        $this->repo()->markCreating($first);
        $this->repo()->markCreating($second);
        $this->repo()->markCreated($first, 'same-id-' . self::ID_OFFSET);

        $this->expectException(Zend_Db_Exception::class);

        $this->repo()->markCreated($second, 'same-id-' . self::ID_OFFSET);
    }

    public function testTheSqliteCopyHasTheColumnsOfTheRealTables(): void
    {
        $sqlite = TcaTestDatabase::create();

        foreach ([SubmissionRepository::TABLE, WebhookEventRepository::TABLE] as $table) {
            $mysqlColumns = array_keys($this->db()->describeTable($table));
            $sqliteColumns = array_keys($sqlite->describeTable($table));

            // open_docid is a MySQL generated column, replaced by a partial unique index in SQLite
            self::assertSame(array_values(array_diff($mysqlColumns, ['open_docid'])), $sqliteColumns, $table);
        }
    }
}
