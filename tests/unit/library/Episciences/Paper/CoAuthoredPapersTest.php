<?php

declare(strict_types=1);

namespace unit\library\Episciences\Paper;

use Episciences\Paper\CoAuthoredPapers;
use Episciences_Acl;
use unit\modules\ControllerTestCase;

final class CoAuthoredPapersTest extends ControllerTestCase
{
    public function testCoAuthoredVersionsAreFoundInOneQuery(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $this->coAuthoredDocIds = [12];

        self::assertSame([12 => true], CoAuthoredPapers::among([11, 12]));

        $selects = $this->db->selects();
        self::assertCount(1, $selects);
        self::assertStringContainsString('paper.RVID = ' . RVID, $selects[0]);
        self::assertStringContainsString("ITEM = 'paper'", $selects[0]);
        self::assertStringContainsString("ROLEID = '" . Episciences_Acl::ROLE_CO_AUTHOR . "'", $selects[0]);
        self::assertStringContainsString('UID IN (' . self::UID . ')', $selects[0]);
        self::assertStringContainsString('paper.DOCID IN (11, 12)', $selects[0]);
    }

    public function testOriginalIdentityIsLookedUpToo(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY], 99);
        $this->impersonate([Episciences_Acl::ROLE_EDITOR], self::UID);

        CoAuthoredPapers::among([12]);

        self::assertStringContainsString('UID IN (' . self::UID . ', 99)', $this->db->selects()[0]);
    }

    public function testNothingIsQueriedWithoutPaperNorUser(): void
    {
        self::assertSame([], CoAuthoredPapers::among([12]));
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        self::assertSame([], CoAuthoredPapers::among([]));

        self::assertSame([], $this->db->selects());
    }
}
