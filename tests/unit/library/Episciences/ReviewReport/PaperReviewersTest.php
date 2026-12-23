<?php

declare(strict_types=1);

namespace unit\library\Episciences\ReviewReport;

use Episciences\ReviewReport\PaperReviewers;
use PHPUnit\Framework\TestCase;
use Zend_Db_Adapter_Abstract;
use Zend_Db_Table_Abstract;

final class PaperReviewersTest extends TestCase
{
    private const PAPER_ID = 999304;
    private const LATEST_VERSION = 999305;

    private Zend_Db_Adapter_Abstract $db;

    protected function setUp(): void
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        self::assertInstanceOf(Zend_Db_Adapter_Abstract::class, $db);
        $this->db = $db;
        $this->db->beginTransaction();

        foreach ([self::PAPER_ID, self::LATEST_VERSION] as $version => $docId) {
            $this->db->insert(T_PAPERS, [
                'DOCID' => $docId, 'PAPERID' => self::PAPER_ID, 'RVID' => RVID, 'VID' => 0, 'SID' => 0, 'UID' => 1,
                'STATUS' => 16, 'IDENTIFIER' => 'test-' . $docId, 'VERSION' => $version + 1, 'REPOID' => 2, 'RECORD' => '',
                'WHEN' => '2020-01-01 00:00:00', 'SUBMISSION_DATE' => '2020-01-01 00:00:00', 'MODIFICATION_DATE' => '2020-01-01 00:00:00',
            ]);
        }
    }

    protected function tearDown(): void
    {
        $this->db->rollBack();
    }

    public function testEveryoneWhoReviewedAnyVersionIsFound(): void
    {
        $this->assign(11, self::LATEST_VERSION, 'active');
        $this->assign(12, self::PAPER_ID, 'active');
        $this->assign(13, self::PAPER_ID, 'inactive');
        $this->assign(14, self::PAPER_ID, 'declined');
        $this->assign(15, self::PAPER_ID, 'pending');
        $this->assign(16, self::PAPER_ID, 'active', 'editor');
        $this->assign(17, 999306, 'active');
        $this->db->insert(T_REVIEWER_REPORTS, [
            'UID' => 18, 'ONBEHALF_UID' => 19, 'DOCID' => self::PAPER_ID, 'STATUS' => 2, 'CREATION_DATE' => '2020-01-01 00:00:00',
        ]);

        self::assertEqualsCanonicalizing([11, 12, 13, 18, 19], (new PaperReviewers($this->db))->uids(self::PAPER_ID));
    }

    private function assign(int $uid, int $docId, string $status, string $role = 'reviewer'): void
    {
        $this->db->insert(T_ASSIGNMENTS, [
            'RVID' => RVID, 'ITEM' => 'paper', 'ITEMID' => $docId, 'UID' => $uid, 'TMP_USER' => 0,
            'ROLEID' => $role, 'STATUS' => $status, 'WHEN' => '2020-01-01 00:00:00',
        ]);
    }
}
