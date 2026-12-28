<?php

declare(strict_types=1);

namespace unit\library\Episciences\Tca\Repository;

use Episciences\Tca\Repository\SubmissionState;
use Zend_Db_Adapter_Pdo_Sqlite;

/**
 * In-memory SQLite copy of the Turnitin tables (src/mysql/2026-11-24-tca-submissions.sql), of the PAPERS columns
 * the retention purge reads, and of REVIEW_SETTING (similarity check settings of the journals), for the repository tests.
 *
 * The constraints the code relies on are kept: the unique submission id, the unique body hash, and one open check per
 * version (a partial unique index here, the unique generated column open_docid in MySQL).
 * MysqlTcaRepositoryTest compares these columns with the real table.
 */
final class TcaTestDatabase
{
    public static function create(): Zend_Db_Adapter_Pdo_Sqlite
    {
        $db = new Zend_Db_Adapter_Pdo_Sqlite(['dbname' => ':memory:']);
        self::addLockFunctions($db);

        $db->query(
            'CREATE TABLE tca_submissions (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                docid INTEGER NOT NULL,
                paperid INTEGER NOT NULL,
                rvid INTEGER NOT NULL,
                owner_uid INTEGER,
                submitter_uid INTEGER,
                submission_id TEXT UNIQUE,
                status TEXT NOT NULL,
                failed_step TEXT,
                error_code TEXT,
                last_error TEXT,
                overall_match_percentage REAL,
                internet_match_percentage REAL,
                publication_match_percentage REAL,
                submitted_works_match_percentage REAL,
                top_source_largest_matched_word_count INTEGER,
                top_matches TEXT,
                pdf_id TEXT,
                pdf_path TEXT,
                time_requested TEXT,
                time_generated TEXT,
                status_changed_at TEXT NOT NULL,
                last_polled_at TEXT,
                revision INTEGER NOT NULL DEFAULT 0,
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL,
                purged_at TEXT
            )'
        );
        // The partial index stands for the generated column open_docid of the migration, built from the same states
        $finalStates = implode(', ', array_map(static fn(string $state): string => "'" . $state . "'", SubmissionState::values(SubmissionState::finalStates())));
        $db->query(sprintf('CREATE UNIQUE INDEX uniq_open_docid ON tca_submissions (docid) WHERE status NOT IN (%s)', $finalStates));

        $db->query(
            'CREATE TABLE tca_webhook_events (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                event_type TEXT NOT NULL,
                submission_id TEXT,
                body_sha256 TEXT NOT NULL UNIQUE,
                payload TEXT NOT NULL,
                status TEXT NOT NULL,
                received_at TEXT NOT NULL,
                processed_at TEXT
            )'
        );

        $db->query(
            'CREATE TABLE PAPERS (
                DOCID INTEGER PRIMARY KEY,
                PAPERID INTEGER,
                STATUS INTEGER NOT NULL,
                PUBLICATION_DATE TEXT
            )'
        );

        $db->query(
            'CREATE TABLE REVIEW_SETTING (
                RVID INTEGER NOT NULL,
                SETTING TEXT NOT NULL,
                VALUE TEXT,
                PRIMARY KEY (RVID, SETTING)
            )'
        );

        return $db;
    }

    /**
     * GET_LOCK(name, timeout) and RELEASE_LOCK(name) of MySQL (RunLock), for this connection: a lock taken by
     * holdLockElsewhere() is held by another session, GET_LOCK answers 0.
     */
    private static function addLockFunctions(Zend_Db_Adapter_Pdo_Sqlite $db): void
    {
        $pdo = $db->getConnection();
        $locks = new \ArrayObject();
        $pdo->sqliteCreateFunction('GET_LOCK', static function (string $name) use ($locks): int {
            if (($locks[$name] ?? null) === 'elsewhere') {
                return 0;
            }
            $locks[$name] = 'here';

            return 1;
        }, 2);
        $pdo->sqliteCreateFunction('RELEASE_LOCK', static function (string $name) use ($locks): ?int {
            if (($locks[$name] ?? null) !== 'here') {
                return ($locks[$name] ?? null) === null ? null : 0;
            }
            unset($locks[$name]);

            return 1;
        }, 1);
        $pdo->sqliteCreateFunction('HOLD_LOCK_ELSEWHERE', static function (string $name) use ($locks): int {
            $locks[$name] = 'elsewhere';

            return 1;
        }, 1);
        $pdo->sqliteCreateFunction('IS_USED_LOCK', static fn(string $name): ?int => isset($locks[$name]) ? 1 : null, 1);
    }

    /** Takes the lock RunLock would take for $name, as another session (another run of the command) would. */
    public static function holdLockElsewhere(Zend_Db_Adapter_Pdo_Sqlite $db, string $scopedName): void
    {
        $db->fetchOne('SELECT HOLD_LOCK_ELSEWHERE(?)', [$scopedName]);
    }
}
