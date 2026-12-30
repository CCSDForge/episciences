<?php

declare(strict_types=1);

namespace unit\library\Episciences\Paper;

use Episciences\Paper\CoAuthoredPapers;
use Episciences_Acl;
use Episciences_Auth;
use Episciences_PapersManager;
use Episciences_User;
use PHPUnit\Framework\TestCase;
use Zend_Auth;
use Zend_Db_Adapter_Abstract;
use Zend_Db_Select;
use Zend_Db_Table_Abstract;
use Zend_Registry;

/**
 * Papers with several versions, in the database: a co-author of the second version is one of the paper.
 * Rows are inserted in a transaction that is rolled back after each test.
 */
final class CoAuthoredPapersQueryTest extends TestCase
{
    private const int UID = 999402;
    private const int REVIEWER_UID = 999403;
    private const int FIRST_VERSION = 999411;
    private const int SECOND_VERSION = 999412;
    private const int OTHER_PAPER = 999413;
    private const int OTHER_JOURNAL_PAPER = 999414;

    private Zend_Db_Adapter_Abstract $db;

    private mixed $previousIdentity = null;

    private mixed $previousCoiSetting = null;

    protected function setUp(): void
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        if (!$db instanceof Zend_Db_Adapter_Abstract) {
            self::markTestSkipped('No database adapter available.');
        }
        $this->db = $db;
        $this->previousIdentity = Zend_Auth::getInstance()->getIdentity();
        $user = new Episciences_User();
        $user->setUid(self::UID);
        Episciences_Auth::setIdentity($user);
        // when enabled, the filter by reviewer also requires an answer to the conflict of interest declaration
        $this->previousCoiSetting = Zend_Registry::isRegistered('isCoiEnabled') ? Zend_Registry::get('isCoiEnabled') : null;
        Zend_Registry::set('isCoiEnabled', false);
        $this->db->beginTransaction();

        $this->givenVersion(self::FIRST_VERSION, self::FIRST_VERSION);
        $this->givenVersion(self::SECOND_VERSION, self::FIRST_VERSION);
        $this->givenVersion(self::OTHER_PAPER, self::OTHER_PAPER);
        $this->givenVersion(self::OTHER_JOURNAL_PAPER, self::OTHER_JOURNAL_PAPER, RVID + 1);
        $this->assign(self::SECOND_VERSION, self::UID, Episciences_Acl::ROLE_CO_AUTHOR);
        $this->assign(self::OTHER_JOURNAL_PAPER, self::UID, Episciences_Acl::ROLE_CO_AUTHOR, RVID + 1);
        $this->assign(self::OTHER_PAPER, self::UID, Episciences_Acl::ROLE_EDITOR);
    }

    protected function tearDown(): void
    {
        $this->db->rollBack();
        $this->previousCoiSetting === null
            ? Zend_Registry::getInstance()->offsetUnset('isCoiEnabled')
            : Zend_Registry::set('isCoiEnabled', $this->previousCoiSetting);
        $storage = Zend_Auth::getInstance()->getStorage();
        $this->previousIdentity === null ? $storage->clear() : $storage->write($this->previousIdentity);
    }

    public function testEveryVersionOfACoAuthoredPaperOfTheJournalIsFound(): void
    {
        $found = array_keys(CoAuthoredPapers::among([
            self::FIRST_VERSION, self::SECOND_VERSION, self::OTHER_PAPER, self::OTHER_JOURNAL_PAPER,
        ]));
        sort($found);

        self::assertSame([self::FIRST_VERSION, self::SECOND_VERSION], $found);
        self::assertSame([self::FIRST_VERSION => true], CoAuthoredPapers::among([self::FIRST_VERSION]));
    }

    public function testTheFilterByReviewerLeavesOutTheCoAuthoredPapers(): void
    {
        foreach ([self::FIRST_VERSION, self::SECOND_VERSION, self::OTHER_PAPER] as $docId) {
            $this->assign($docId, self::REVIEWER_UID, Episciences_Acl::ROLE_REVIEWER);
        }

        $select = Episciences_PapersManager::getListQuery(['is' => ['rvid' => RVID, 'reviewers' => [self::REVIEWER_UID]]]);

        self::assertInstanceOf(Zend_Db_Select::class, $select);
        self::assertSame([self::OTHER_PAPER], array_map(intval(...), array_column($this->db->fetchAll($select), 'DOCID')));
    }

    private function givenVersion(int $docId, int $paperId, int $rvId = RVID): void
    {
        $this->db->insert(T_PAPERS, [
            'DOCID' => $docId,
            'PAPERID' => $paperId,
            'RVID' => $rvId,
            'UID' => 999499,
            'STATUS' => 0,
            'IDENTIFIER' => 'co-authored-' . $docId,
            'VERSION' => 1,
            'REPOID' => 1,
            'RECORD' => '',
            'WHEN' => '2026-01-01 00:00:00',
            'SUBMISSION_DATE' => '2026-01-01 00:00:00',
        ]);
    }

    private function assign(int $docId, int $uid, string $role, int $rvId = RVID): void
    {
        $this->db->insert(T_ASSIGNMENTS, [
            'RVID' => $rvId,
            'ITEMID' => $docId,
            'ITEM' => 'paper',
            'UID' => $uid,
            'TMP_USER' => 0,
            'ROLEID' => $role,
            'STATUS' => 'active',
            'WHEN' => '2026-01-01 00:00:00',
        ]);
    }
}
