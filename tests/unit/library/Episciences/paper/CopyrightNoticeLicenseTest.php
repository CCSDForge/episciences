<?php

declare(strict_types=1);

namespace unit\library\Episciences\paper;

use Episciences_Paper_LicenceManager;
use PHPUnit\Framework\TestCase;
use Zend_Db_Adapter_Abstract;
use Zend_Db_Table_Abstract;

/**
 * The HAL copyright notice is stored as the repository returns it, but read as no license
 *
 * @covers \Episciences_Paper_LicenceManager::getLicenceByDocId
 */
final class CopyrightNoticeLicenseTest extends TestCase
{
    /** DOCIDs outside the range of the test data */
    private const COPYRIGHT = 2000000041;
    private const LICENSE = 2000000042;

    private const COPYRIGHT_URL = 'http://hal.archives-ouvertes.fr/licences/copyright/';
    private const LICENSE_URL = 'https://creativecommons.org/licenses/by/4.0';

    private ?Zend_Db_Adapter_Abstract $db = null;

    protected function setUp(): void
    {
        $this->db = Zend_Db_Table_Abstract::getDefaultAdapter();

        if ($this->db === null) {
            $this->markTestSkipped('No database adapter.');
        }

        // Rolled back in tearDown()
        $this->db->beginTransaction();

        $where = $this->db->quoteInto('docid IN (?)', [self::COPYRIGHT, self::LICENSE]);
        $this->db->delete(T_PAPER_LICENCES, $where);
        $this->db->delete(T_PAPER_LICENSE_CODE, $where);

        $this->db->insert(T_PAPER_LICENCES, ['licence' => self::COPYRIGHT_URL, 'docid' => self::COPYRIGHT, 'source_id' => 1]);
        $this->db->insert(T_PAPER_LICENCES, ['licence' => self::LICENSE_URL, 'docid' => self::LICENSE, 'source_id' => 1]);
    }

    protected function tearDown(): void
    {
        $this->db?->rollBack();
    }

    public function testCopyrightNoticeIsReadAsNoLicense(): void
    {
        self::assertSame('', Episciences_Paper_LicenceManager::getLicenceByDocId(self::COPYRIGHT));
    }

    public function testCopyrightNoticeIsKeptAsStored(): void
    {
        self::assertSame(
            self::COPYRIGHT_URL,
            Episciences_Paper_LicenceManager::getLicenceObjectByDocId(self::COPYRIGHT)?->getLicence()
        );
    }

    public function testLicenseIsRead(): void
    {
        self::assertSame(self::LICENSE_URL, Episciences_Paper_LicenceManager::getLicenceByDocId(self::LICENSE));
    }
}
