<?php

declare(strict_types=1);

namespace integration\library\Episciences\Tca;

use Episciences\Tca\Repository\SubmissionRepository;
use Episciences_Acl;
use Episciences_PapersManager;
use Episciences_User;
use Episciences_User_Assignment;
use Zend_Auth;
use PHPUnit\Framework\TestCase;
use Zend_Db_Adapter_Pdo_Mysql;
use Zend_Db_Table_Abstract;

/**
 * The sort of the paper list by similarity score, run on MySQL together with the filters of the list and its search:
 * these write DOCID without a table prefix, which a column of the sort subquery named docid made ambiguous (MySQL
 * error 1052). Comparing the SQL text cannot show it.
 *
 * Every test runs in a transaction rolled back afterwards, with DOCIDs above ID_OFFSET.
 * Skipped without a MySQL database holding the Turnitin tables.
 *
 * @coversNothing
 */
final class MysqlSimilaritySortTest extends TestCase
{
    private const int ID_OFFSET = 900_100_000;

    /** DOCID => score; null: never checked */
    private const array SCORES = [self::ID_OFFSET + 1 => 12, self::ID_OFFSET + 2 => 87, self::ID_OFFSET + 3 => null, self::ID_OFFSET + 4 => 40];

    private ?Zend_Db_Adapter_Pdo_Mysql $db = null;

    protected function setUp(): void
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();

        if (!$db instanceof Zend_Db_Adapter_Pdo_Mysql) {
            self::markTestSkipped('No MySQL database adapter available.');
        }

        if (!in_array(SubmissionRepository::TABLE, $db->listTables(), true)) {
            self::markTestSkipped('The Turnitin tables are missing: apply src/mysql/2026-11-24-tca-submissions.sql.');
        }

        $this->db = $db;
        $db->beginTransaction();

        foreach (self::SCORES as $docId => $score) {
            $this->insertPaper($docId);

            if ($score !== null) {
                $this->insertCheck($docId, $score);
            }
        }
    }

    protected function tearDown(): void
    {
        $this->db?->rollBack();
    }

    public function testTheSortByScoreRunsWithAFilterOnTheVersions(): void
    {
        self::assertSame(
            [self::ID_OFFSET + 2, self::ID_OFFSET + 4, self::ID_OFFSET + 1, self::ID_OFFSET + 3],
            $this->sortedDocIds(['is' => ['docid' => array_keys(self::SCORES)]])
        );
    }

    public function testTheSortByScoreRunsWithTheFiltersOfTheList(): void
    {
        $versions = ['docid' => array_keys(self::SCORES)];
        $filters = [
            'volume' => ['vid' => [self::ID_OFFSET]],
            'DOI' => ['doi' => ['without']],
            'editor' => ['editors' => [self::ID_OFFSET]],
            'reviewer' => ['reviewers' => [self::ID_OFFSET]],
        ];

        foreach ($filters as $name => $filter) {
            // Runs without an ambiguous column, and keeps to the versions asked for (which rows match depends on the
            // other tables of the database)
            self::assertSame([], array_diff($this->sortedDocIds(['is' => $versions + $filter]), array_keys(self::SCORES)), $name);
        }
    }

    public function testTheSortByScoreRunsWithTheSearchOfTheList(): void
    {
        self::assertSame(
            [self::ID_OFFSET + 2],
            $this->sortedDocIds(['is' => ['docid' => array_keys(self::SCORES)], 'list_search' => (string)(self::ID_OFFSET + 2)], true)
        );
    }

    /** The versions the user is a co-author of get no score: their rank would reveal it */
    public function testTheVersionsTheUserIsACoAuthorOfAreNotRankedByScore(): void
    {
        $uid = self::ID_OFFSET;
        $this->db()->insert(T_ASSIGNMENTS, [
            'RVID' => RVID,
            'ITEMID' => self::ID_OFFSET + 2,
            'ITEM' => Episciences_User_Assignment::ITEM_PAPER,
            'UID' => $uid,
            'ROLEID' => Episciences_Acl::ROLE_CO_AUTHOR,
            'STATUS' => Episciences_User_Assignment::STATUS_ACTIVE,
            'WHEN' => '2020-01-01 00:00:00',
        ]);
        $user = new Episciences_User();
        $user->setUid($uid);
        Zend_Auth::getInstance()->getStorage()->write($user);

        try {
            $sorted = $this->sortedDocIds(['is' => ['docid' => array_keys(self::SCORES)]]);
        } finally {
            Zend_Auth::getInstance()->clearIdentity();
        }

        self::assertSame([self::ID_OFFSET + 4, self::ID_OFFSET + 1, self::ID_OFFSET + 2, self::ID_OFFSET + 3], $sorted);
    }

    /**
     * @param array<string, mixed> $settings
     * @return list<int>
     */
    private function sortedDocIds(array $settings, bool $withSearch = false): array
    {
        $select = Episciences_PapersManager::getListQuery($settings + ['order' => ['similarity_sort DESC', 'docid ASC']], $withSearch);

        return array_map(intval(...), array_column($this->db()->fetchAll($select), 'DOCID'));
    }

    private function insertPaper(int $docId): void
    {
        $this->db()->insert('PAPERS', [
            'DOCID' => $docId,
            'PAPERID' => $docId,
            'RVID' => RVID,
            'UID' => 1,
            'IDENTIFIER' => 'tca-sort-test-' . $docId,
            'REPOID' => 0,
            'RECORD' => '',
            'STATUS' => 0,
            'WHEN' => '2020-01-01 00:00:00',
            'SUBMISSION_DATE' => '2020-01-01 00:00:00',
        ]);
    }

    private function insertCheck(int $docId, int $score): void
    {
        $this->db()->insert(SubmissionRepository::TABLE, [
            'docid' => $docId,
            'paperid' => $docId,
            'rvid' => RVID,
            'status' => 'COMPLETE',
            'overall_match_percentage' => $score,
            'status_changed_at' => '2020-01-01 00:00:00',
            'created_at' => '2020-01-01 00:00:00',
            'updated_at' => '2020-01-01 00:00:00',
        ]);
    }

    private function db(): Zend_Db_Adapter_Pdo_Mysql
    {
        self::assertNotNull($this->db);

        return $this->db;
    }
}
