<?php

declare(strict_types=1);

namespace unit\library\Episciences\Tca\Repository;

use Episciences\Tca\Repository\SubmissionState;
use Zend_Db_Adapter_Pdo_Sqlite;
use Zend_Db_Exception;

/**
 * The repository scenarios on an in-memory SQLite database, plus the failures only SQLite can simulate here.
 *
 * @covers \Episciences\Tca\Repository\SubmissionRepository
 * @covers \Episciences\Tca\Repository\SubmissionRecord
 * @covers \Episciences\Tca\Repository\SubmissionState
 * @covers \Episciences\Tca\Repository\WebhookEventRepository
 * @covers \Episciences\Tca\Repository\RecordedWebhookEvent
 * @covers \Episciences\Tca\Repository\DuplicateKey
 * @covers \Episciences\Tca\Repository\UtcDateTime
 */
final class SqliteTcaRepositoryTest extends TcaRepositoryTestCase
{
    protected function createAdapter(): Zend_Db_Adapter_Pdo_Sqlite
    {
        return TcaTestDatabase::create();
    }

    protected function insertPaper(int $docId, int $paperId, int $status, ?string $publicationDate): void
    {
        $this->db()->insert('PAPERS', ['DOCID' => $docId, 'PAPERID' => $paperId, 'STATUS' => $status, 'PUBLICATION_DATE' => $publicationDate]);
    }

    public function testAnIntegrityErrorThatIsNotADuplicateIsNotSwallowed(): void
    {
        // SQLSTATE 23000 without any duplicate: the error must surface, not read as "already received"
        $this->db()->query("CREATE TRIGGER refuse BEFORE INSERT ON tca_webhook_events BEGIN SELECT RAISE(ABORT, 'refused'); END");

        $this->expectException(Zend_Db_Exception::class);

        $this->events()->record('SUBMISSION_COMPLETE', null, '{"a":1}');
    }

    public function testAnIntegrityErrorOnCreationIsNotReadAsAnOpenCheck(): void
    {
        $this->db()->query("CREATE TRIGGER refuse BEFORE INSERT ON tca_submissions BEGIN SELECT RAISE(ABORT, 'refused'); END");

        $this->expectException(Zend_Db_Exception::class);

        $this->repo()->create(self::id(1), self::id(1), 1, 1, 1);
    }

    public function testOtherDatabaseErrorsAreNotSwallowed(): void
    {
        $this->db()->query('DROP TABLE tca_webhook_events');

        $this->expectException(Zend_Db_Exception::class);

        $this->events()->record('SUBMISSION_COMPLETE', null, '{"a":1}');
    }

    public function testUnreadableValuesDoNotBreakTheRecord(): void
    {
        $id = $this->create(1)->id;
        $this->db()->update('tca_submissions', ['status' => 'FUTURE_STATE', 'top_matches' => 'not json', 'failed_step' => 'OTHER'], ['id = ?' => $id]);

        $record = $this->repo()->get($id);

        // An unknown status can only come from a newer version of the code: read as blocked, never as final
        self::assertSame(SubmissionState::FAILED, $record->state);
        self::assertNull($record->failedStep);
        self::assertSame([], $record->topMatches);
    }
}
