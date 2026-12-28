<?php

declare(strict_types=1);

namespace unit\library\Episciences\paper;

use Ccsd_Db_Adapter_Cas;
use Episciences\Paper\Export;
use Episciences_Paper;
use Episciences_Paper_Tei;
use Episciences_Review;
use Episciences_User;
use Episciences_Volume;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use unit\modules\support\RecordingDbAdapter;
use Zend_Db_Adapter_Abstract;
use Zend_Db_Table_Abstract;
use Zend_Registry;

/**
 * The exports stored in the Solr index read the contributor and the volume editors from the
 * local USER table: building them must not send any query to the CAS database.
 */
final class ExportUsersWithoutCasTest extends TestCase
{
    private const int UID = 42;
    private const int UNKNOWN_UID = 43;
    private const int RVID_UNDER_TEST = 987;

    private ?Zend_Db_Adapter_Abstract $previousAdapter = null;
    private mixed $previousCasAdapter = null;
    private ?RecordingDbAdapter $casDb = null;

    #[\Override]
    protected function setUp(): void
    {
        $user = [
            'UID' => self::UID,
            'uuid' => '00000000-0000-4000-8000-000000000042',
            'LANGUEID' => 'en',
            'SCREEN_NAME' => 'Ada Lovelace',
            'USERNAME' => 'alovelace',
            'EMAIL' => 'ada.lovelace@example.org',
            'FIRSTNAME' => 'Ada',
            'LASTNAME' => 'Lovelace',
            'ORCID' => '0000-0000-0000-0042',
        ];
        $db = (new RecordingDbAdapter())
            ->respondTo('/FROM `USER_ASSIGNMENT`/', [['UID' => self::UID, 'STATUS' => 'active', 'WHEN' => '2026-01-01 00:00:00']])
            ->respondTo('/FROM `USER`.*UID = ' . self::UID . '\b/s', [$user]);

        $this->previousAdapter = Zend_Db_Table_Abstract::getDefaultAdapter();
        Zend_Db_Table_Abstract::setDefaultAdapter($db);

        $this->casDb = new RecordingDbAdapter();
        $property = new ReflectionProperty(Ccsd_Db_Adapter_Cas::class, 'cas_adapter');
        $this->previousCasAdapter = $property->getValue();
        $property->setValue(null, $this->casDb);

        Episciences_User::clearStaticCache();
    }

    #[\Override]
    protected function tearDown(): void
    {
        Zend_Db_Table_Abstract::setDefaultAdapter($this->previousAdapter);
        (new ReflectionProperty(Ccsd_Db_Adapter_Cas::class, 'cas_adapter'))->setValue(null, $this->previousCasAdapter);
        Episciences_User::clearStaticCache();

        $key = 'reviewSettings-' . self::RVID_UNDER_TEST;
        if (Zend_Registry::isRegistered($key)) {
            Zend_Registry::getInstance()->offsetUnset($key);
        }
    }

    public function testTheTeiSubmitterIsReadLocally(): void
    {
        $submitter = $this->teiOf(self::UID)->getSubmitter();

        self::assertSame(self::UID, (int)$submitter->getUid());
        self::assertSame('Ada', $submitter->getFirstname());
        self::assertSame('Lovelace', $submitter->getLastname());
        $this->assertCasIsNotQueried();
    }

    public function testTheTeiSubmitterIsEmptyWithoutLocalAccount(): void
    {
        self::assertEmpty($this->teiOf(self::UNKNOWN_UID)->getSubmitter()->getLastname());
        $this->assertCasIsNotQueried();
    }

    public function testTheVolumeEditorsAreReadLocally(): void
    {
        $volume = new Episciences_Volume();
        $volume->setVid(7);
        $volume->setRvid(self::RVID_UNDER_TEST);

        $editors = $volume->getEditors();

        self::assertSame([self::UID], array_keys($editors));
        self::assertSame('Ada', $editors[self::UID]->getFirstname());
        self::assertSame('Lovelace', $editors[self::UID]->getLastname());
        self::assertSame('0000-0000-0000-0042', $editors[self::UID]->getOrcid());
        self::assertSame('active', $editors[self::UID]->getStatus());
        $this->assertCasIsNotQueried();
    }

    public function testTheDublinCoreContributorIsReadLocally(): void
    {
        self::assertStringContainsString('<dc:contributor>Ada Lovelace</dc:contributor>', $this->dublinCoreOf(self::UID));
        $this->assertCasIsNotQueried();
    }

    public function testTheDublinCoreHasNoContributorWithoutLocalAccount(): void
    {
        self::assertStringNotContainsString('dc:contributor', $this->dublinCoreOf(self::UNKNOWN_UID));
        $this->assertCasIsNotQueried();
    }

    private function assertCasIsNotQueried(): void
    {
        self::assertSame([], $this->casDb?->queries());
    }

    private function teiOf(int $uid): Episciences_Paper_Tei
    {
        $tei = (new \ReflectionClass(Episciences_Paper_Tei::class))->newInstanceWithoutConstructor();
        (new ReflectionProperty(Episciences_Paper_Tei::class, '_paper'))->setValue($tei, $this->paperOf($uid));

        return $tei;
    }

    private function dublinCoreOf(int $uid): string
    {
        $journal = $this->createMock(Episciences_Review::class);
        $journal->method('getName')->willReturn('Test journal');
        $journal->method('getUrl')->willReturn('https://journal.example.org');
        Zend_Registry::set('reviewSettings-' . self::RVID_UNDER_TEST, $journal);

        return (string)Export::getDc($this->paperOf($uid));
    }

    private function paperOf(int $uid): Episciences_Paper
    {
        $paper = $this->getMockBuilder(Episciences_Paper::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getUid', 'getRvid', 'getDocid', 'getDoi', 'getMetadata', 'getAllAbstracts', 'getCitation', 'getPublication_date'])
            ->getMock();
        $paper->method('getUid')->willReturn($uid);
        $paper->method('getRvid')->willReturn(self::RVID_UNDER_TEST);
        $paper->method('getDocid')->willReturn(1);
        $paper->method('getDoi')->willReturn('');
        $paper->method('getMetadata')->willReturnCallback(static fn(?string $key = null): array|string => $key === 'title' ? ['en' => 'A title'] : '');
        $paper->method('getAllAbstracts')->willReturn([]);
        $paper->method('getCitation')->willReturn('');
        $paper->method('getPublication_date')->willReturn('');

        return $paper;
    }
}
