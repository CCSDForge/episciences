<?php

declare(strict_types=1);

namespace unit\library\Episciences\paper;

use Episciences\Paper\Spdx\LicenseCodeManager;
use Episciences_Paper;
use Episciences_Paper_LicenceManager;
use Episciences_Paper_Logger;
use PHPUnit\Framework\TestCase;
use Zend_Db_Adapter_Abstract;
use Zend_Db_Table_Abstract;

/**
 * "No license" chosen by the journal (raw license NONE), against the test database, on paper licenses inserted by the
 * test (DOCIDs without paper). Everything is rolled back in tearDown().
 *
 * @covers Episciences_Paper_LicenceManager
 * @covers \Episciences\Paper\Spdx\LicenseCodeManager::deleteByDocId
 */
final class NoLicenseTest extends TestCase
{
    /** DOCIDs outside the range of the test data */
    private const HAL_LICENSE = 2000000021;
    private const JOURNAL_CODE = 2000000022;
    private const NO_LICENSE = 2000000023;
    private const NO_LICENSE_WITHOUT_UID = 2000000024;
    private const WITHOUT_ROW = 2000000025;

    private const PAPERID = 2000000020;
    private const RVID = 999999;
    private const UID = 666;

    private const CC_BY_NC_ND = 'https://creativecommons.org/licenses/by-nc-nd/4.0';

    /** docid => [licence, uid, code] */
    private const FIXTURES = [
        self::HAL_LICENSE => [self::CC_BY_NC_ND, null, null],
        self::JOURNAL_CODE => [self::CC_BY_NC_ND, 1, 'CC-BY-4.0'],
        self::NO_LICENSE => [Episciences_Paper_LicenceManager::NO_LICENSE, 1, null],
        self::NO_LICENSE_WITHOUT_UID => [Episciences_Paper_LicenceManager::NO_LICENSE, null, null],
    ];

    private ?Zend_Db_Adapter_Abstract $db = null;

    protected function setUp(): void
    {
        $this->db = Zend_Db_Table_Abstract::getDefaultAdapter();

        if ($this->db === null) {
            $this->markTestSkipped('No database adapter.');
        }

        $this->db->beginTransaction();

        $docIds = [...array_keys(self::FIXTURES), self::WITHOUT_ROW];
        $where = $this->db->quoteInto('docid IN (?)', $docIds);
        $this->db->delete(T_PAPER_LICENCES, $where);
        $this->db->delete(T_PAPER_LICENSE_CODE, $where);
        $this->db->delete(T_LOGS, $this->db->quoteInto('DOCID IN (?)', $docIds));

        foreach (self::FIXTURES as $docId => [$licence, $uid, $code]) {
            $this->db->insert(T_PAPER_LICENCES, ['licence' => $licence, 'docid' => $docId, 'source_id' => 1, 'uid' => $uid]);

            if ($code !== null) {
                $this->db->insert(T_PAPER_LICENSE_CODE, ['docid' => $docId, 'code' => $code]);
            }
        }
    }

    protected function tearDown(): void
    {
        $this->db?->rollBack();
    }

    /**
     * @dataProvider noLicenseProvider
     */
    public function testIsNoLicense(string $licence, bool $expected): void
    {
        self::assertSame($expected, Episciences_Paper_LicenceManager::isNoLicense($licence));
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function noLicenseProvider(): array
    {
        return [
            'NONE' => ['NONE', true],
            'lower case, spaces' => [' none ', true],
            'empty' => ['', false],
            'NOASSERTION' => ['NOASSERTION', false],
            'license URL' => [self::CC_BY_NC_ND, false],
        ];
    }

    public function testNoLicenseIsReadAsNoLicense(): void
    {
        self::assertSame('', Episciences_Paper_LicenceManager::getLicenceByDocId(self::NO_LICENSE));
        self::assertSame(self::CC_BY_NC_ND, Episciences_Paper_LicenceManager::getLicenceByDocId(self::HAL_LICENSE));
    }

    public function testIsNoLicenseChosen(): void
    {
        self::assertTrue(Episciences_Paper_LicenceManager::isNoLicenseChosen(self::NO_LICENSE));
        self::assertTrue(Episciences_Paper_LicenceManager::isNoLicenseChosen(self::NO_LICENSE_WITHOUT_UID));
        self::assertFalse(Episciences_Paper_LicenceManager::isNoLicenseChosen(self::HAL_LICENSE));
        self::assertFalse(Episciences_Paper_LicenceManager::isNoLicenseChosen(self::WITHOUT_ROW));
        self::assertFalse(Episciences_Paper_LicenceManager::isNoLicenseChosen(null));
    }

    public function testLicenseCodeTakesPrecedenceOverNoLicense(): void
    {
        $this->db->insert(T_PAPER_LICENSE_CODE, ['docid' => self::NO_LICENSE, 'code' => 'CC-BY-4.0']);

        self::assertFalse(Episciences_Paper_LicenceManager::isNoLicenseChosen(self::NO_LICENSE));
        self::assertStringContainsString('CC-BY-4.0', Episciences_Paper_LicenceManager::getLicenceByDocId(self::NO_LICENSE));
    }

    public function testSaveNoLicenseReplacesTheRepositoryLicense(): void
    {
        self::assertTrue(Episciences_Paper_LicenceManager::saveNoLicense($this->paper(self::HAL_LICENSE), self::UID, 'Jane Doe'));

        self::assertSame(
            ['licence' => Episciences_Paper_LicenceManager::NO_LICENSE, 'source_id' => '1', 'uid' => (string)self::UID],
            $this->licenceRow(self::HAL_LICENSE)
        );
        self::assertTrue(Episciences_Paper_LicenceManager::isNoLicenseChosen(self::HAL_LICENSE));
        // the order of the keys is not significant
        self::assertEquals(
            ['user' => ['uid' => self::UID, 'fullname' => 'Jane Doe'], 'previousLicense' => self::CC_BY_NC_ND, 'newLicense' => ''],
            $this->loggedDetails(self::HAL_LICENSE)
        );
    }

    public function testSaveNoLicenseRemovesTheLicenseCode(): void
    {
        self::assertTrue(Episciences_Paper_LicenceManager::saveNoLicense($this->paper(self::JOURNAL_CODE), self::UID));

        self::assertFalse(LicenseCodeManager::getCode(self::JOURNAL_CODE));
        self::assertSame(Episciences_Paper_LicenceManager::NO_LICENSE, $this->licenceRow(self::JOURNAL_CODE)['licence']);
        self::assertSame('CC-BY-4.0', $this->loggedDetails(self::JOURNAL_CODE)['previousLicense']);
    }

    public function testSaveNoLicenseCreatesTheRowAsEpisciences(): void
    {
        self::assertTrue(Episciences_Paper_LicenceManager::saveNoLicense($this->paper(self::WITHOUT_ROW), self::UID));

        self::assertSame(
            ['licence' => Episciences_Paper_LicenceManager::NO_LICENSE, 'source_id' => '0', 'uid' => (string)self::UID],
            $this->licenceRow(self::WITHOUT_ROW)
        );
        self::assertSame('', $this->loggedDetails(self::WITHOUT_ROW)['previousLicense']);
    }

    public function testSaveNoLicenseTwiceWritesNothing(): void
    {
        self::assertFalse(Episciences_Paper_LicenceManager::saveNoLicense($this->paper(self::NO_LICENSE), self::UID));

        self::assertSame('1', $this->licenceRow(self::NO_LICENSE)['uid']);
        self::assertNull($this->loggedDetails(self::NO_LICENSE));
    }

    /**
     * The license of the repository never replaces NONE, even without user (e.g. set by a SQL script)
     */
    public function testRepositoryLicenseDoesNotReplaceNoLicense(): void
    {
        foreach ([self::NO_LICENSE, self::NO_LICENSE_WITHOUT_UID] as $docId) {
            self::assertSame(
                0,
                Episciences_Paper_LicenceManager::insertLicenceFromApiByRepoId('1', self::CC_BY_NC_ND, $docId, 'hal-00000000')
            );
            self::assertSame(Episciences_Paper_LicenceManager::NO_LICENSE, $this->licenceRow($docId)['licence']);
        }
    }

    private function paper(int $docId): Episciences_Paper
    {
        return new Episciences_Paper(['docid' => $docId, 'paperid' => self::PAPERID, 'rvid' => self::RVID]);
    }

    /**
     * @return array{licence: string, source_id: string, uid: ?string}|null
     */
    private function licenceRow(int $docId): ?array
    {
        $row = $this->db->fetchRow(
            $this->db->select()->from(T_PAPER_LICENCES, ['licence', 'source_id', 'uid'])->where('docid = ?', $docId)
        );

        return $row === false ? null : array_map(static fn($value) => $value === null ? null : (string)$value, $row);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function loggedDetails(int $docId): ?array
    {
        $detail = $this->db->fetchOne(
            $this->db->select()
                ->from(T_LOGS, ['DETAIL'])
                ->where('DOCID = ?', $docId)
                ->where('ACTION = ?', Episciences_Paper_Logger::CODE_LICENSE_UPDATED)
        );

        return $detail === false ? null : json_decode((string)$detail, true, 512, JSON_THROW_ON_ERROR);
    }
}
