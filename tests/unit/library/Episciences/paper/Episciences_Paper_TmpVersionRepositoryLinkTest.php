<?php

declare(strict_types=1);

namespace unit\library\Episciences\paper;

use Episciences_Paper;
use Episciences_Repositories;
use Episciences_ReviewsManager;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;
use Zend_Db_Adapter_Abstract;
use Zend_Db_Table_Abstract;
use Zend_Registry;

/**
 * A temporary version (repoid = 0) links to the repository version it was made from, and has no PDF link.
 * Rows are inserted in a transaction that is rolled back after each test.
 *
 * @covers Episciences_Paper::getDocUrl
 * @covers Episciences_Paper::findLatestRepositoryVersion
 * @covers Episciences_Paper::toJson
 */
final class Episciences_Paper_TmpVersionRepositoryLinkTest extends TestCase
{
    private const PAPER_ID = 999005;
    private const JOURNAL_ID = 999005;
    private const EPRINT_REPO_ID = 19;
    private const RECORD = '<record xmlns="http://www.openarchives.org/OAI/2.0/"><metadata>'
        . '<oai_dc:dc xmlns:oai_dc="http://www.openarchives.org/OAI/2.0/oai_dc/" xmlns:dc="http://purl.org/dc/elements/1.1/">'
        . '<dc:title>Title</dc:title><dc:creator>Doe, Jane</dc:creator><dc:language>en</dc:language>'
        . '</oai_dc:dc></metadata></record>';
    private const TMP_IDENTIFIER = self::PAPER_ID . '/["a.pdf","b.pdf"]';

    private ?Zend_Db_Adapter_Abstract $db = null;
    private bool $hadMetadataSources = false;
    private mixed $originalMetadataSources = null;

    protected function setUp(): void
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        if (!$db instanceof Zend_Db_Adapter_Abstract) {
            self::markTestSkipped('No database adapter available.');
        }

        $this->hadMetadataSources = Zend_Registry::isRegistered('metadataSources');
        if ($this->hadMetadataSources) {
            $this->originalMetadataSources = Zend_Registry::get('metadataSources');
        }

        $source = static fn(string $name, string $docUrl, string $paperUrl): array => [
            'name' => $name,
            'type' => 'repository',
            'doc_url' => $docUrl,
            'paper_url' => $paperUrl,
        ];
        Zend_Registry::set('metadataSources', [
            0 => $source('Episciences', '/tmp_files/%%ID', '/tmp_files/%%ID'),
            (int)Episciences_Repositories::HAL_REPO_ID => $source(
                'HAL',
                'https://hal.science/%%IDv%%VERSION',
                'https://hal.science/%%IDv%%VERSION/document'
            ),
            (int)Episciences_Repositories::ZENODO_REPO_ID => $source('Zenodo', 'https://zenodo.org/record/%%ID', ''),
            self::EPRINT_REPO_ID => $source('Cryptology ePrint', 'https://eprint.iacr.org/archive/%%ID', ''),
        ]);
        $this->resetRepositoriesCache();

        $this->db = $db;
        $this->db->beginTransaction();
        $this->db->insert(T_REVIEW, [
            'RVID' => self::JOURNAL_ID,
            'CODE' => 'tmp-version-link-test',
            'NAME' => 'Temporary version link test journal',
            'STATUS' => 1,
            'CREATION' => '2020-01-01 00:00:00',
            'PIWIKID' => 0,
        ]);
    }

    protected function tearDown(): void
    {
        if ($this->db === null) {
            return;
        }

        $this->db->rollBack();
        // The test journal is rolled back: it must not stay in the cache for the next tests
        Episciences_ReviewsManager::clearCache();

        if ($this->hadMetadataSources) {
            Zend_Registry::set('metadataSources', $this->originalMetadataSources);
        } else {
            Zend_Registry::getInstance()->offsetUnset('metadataSources');
        }
        $this->resetRepositoriesCache();
    }

    public function testLinksToTheVersionItWasMadeFrom(): void
    {
        $this->insertVersion(1, 'hal-1', Episciences_Repositories::HAL_REPO_ID, '2020-01-01');
        $first = $this->insertVersion(1.01, self::TMP_IDENTIFIER, 0, '2020-01-02');
        $second = $this->insertVersion(1.02, self::TMP_IDENTIFIER, 0, '2020-01-03');
        $this->insertVersion(2, 'hal-1', Episciences_Repositories::HAL_REPO_ID, '2020-01-04');
        $third = $this->insertVersion(2.01, self::TMP_IDENTIFIER, 0, '2020-01-05');

        self::assertSame('https://hal.science/hal-1v1', $first->getDocUrl(), 'later versions are ignored');
        self::assertSame('https://hal.science/hal-1v1', $second->getDocUrl());
        self::assertSame('https://hal.science/hal-1v2', $third->getDocUrl());
    }

    public function testIgnoresALaterVersionWithTheSameDate(): void
    {
        $this->insertVersion(1, 'hal-1', Episciences_Repositories::HAL_REPO_ID, '2020-01-01');
        $tmp = $this->insertVersion(1.01, self::TMP_IDENTIFIER, 0, '2020-01-02');
        $this->insertVersion(2, 'hal-1', Episciences_Repositories::HAL_REPO_ID, '2020-01-02');

        self::assertSame('https://hal.science/hal-1v1', $tmp->getDocUrl());
    }

    public function testDoesNotBuildTheXmlOfTheLinkedVersion(): void
    {
        $this->insertVersion(1, 'hal-1', Episciences_Repositories::HAL_REPO_ID, '2020-01-01');
        $tmp = $this->insertVersion(1.01, self::TMP_IDENTIFIER, 0, '2020-01-02');

        $linked = (new ReflectionMethod(Episciences_Paper::class, 'findLatestRepositoryVersion'))->invoke($tmp);

        self::assertInstanceOf(Episciences_Paper::class, $linked);
        self::assertFalse($linked->getWithxsl());
    }

    public function testUsesTheIdentifierOfTheVersionWhenEachVersionHasItsOwn(): void
    {
        $this->insertVersion(1, '1000', Episciences_Repositories::ZENODO_REPO_ID, '2020-01-01');
        $this->insertVersion(2, '2000', Episciences_Repositories::ZENODO_REPO_ID, '2020-01-02');
        $tmp = $this->insertVersion(2.01, self::TMP_IDENTIFIER, 0, '2020-01-03');

        self::assertSame('https://zenodo.org/record/2000', $tmp->getDocUrl());
    }

    public function testUsesTheRepositoryOfTheVersionWhenItChanged(): void
    {
        $this->insertVersion(1, '1000', Episciences_Repositories::ZENODO_REPO_ID, '2020-01-01');
        $this->insertVersion(2, 'hal-2', Episciences_Repositories::HAL_REPO_ID, '2020-01-02');
        $tmp = $this->insertVersion(2.01, self::TMP_IDENTIFIER, 0, '2020-01-03');

        self::assertSame('https://hal.science/hal-2v2', $tmp->getDocUrl());
    }

    /**
     * On creation, a temporary version is a clone of the previous one: no docid, and still its date.
     */
    public function testNotSavedYetLinksToTheVersionItWasCopiedFrom(): void
    {
        $this->insertVersion(1, 'hal-1', Episciences_Repositories::HAL_REPO_ID, '2020-01-01');
        $tmp = clone $this->insertVersion(2, 'hal-1', Episciences_Repositories::HAL_REPO_ID, '2020-01-02');
        $tmp->setDocid(null);
        $tmp->setVersion(2.01);
        $tmp->setRepoid(0);
        $tmp->setIdentifier(self::TMP_IDENTIFIER);

        self::assertSame('https://hal.science/hal-1v2', $tmp->getDocUrl());
    }

    public function testDoesNotChangeThePreviousVersions(): void
    {
        $this->insertVersion(1, 'hal-1', Episciences_Repositories::HAL_REPO_ID, '2020-01-01');
        $this->insertVersion(1.01, self::TMP_IDENTIFIER, 0, '2020-01-02');
        $tmp = $this->insertVersion(1.02, self::TMP_IDENTIFIER, 0, '2020-01-03');

        $tmp->getDocUrl();

        self::assertCount(2, $tmp->getPreviousVersions() ?? []);
    }

    public function testJsonDocumentOfATemporaryVersion(): void
    {
        $this->insertVersion(1, 'hal-1', Episciences_Repositories::HAL_REPO_ID, '2020-01-01');
        $tmp = $this->insertVersion(1.01, self::TMP_IDENTIFIER, 0, '2020-01-02');

        $current = $this->currentVersionOfJsonDocument($tmp);

        self::assertSame([
            'name' => 'Episciences',
            'type' => 'repository',
            'doc_url' => 'https://hal.science/hal-1v1',
            'paper_url' => null,
        ], $current['repository']);
        self::assertSame(['a.pdf', 'b.pdf'], array_column($current['files'], 'name'));
    }

    public function testJsonDocumentOfARepositoryVersion(): void
    {
        $paper = $this->insertVersion(1, 'hal-1', Episciences_Repositories::HAL_REPO_ID, '2020-01-01');

        $repository = $this->currentVersionOfJsonDocument($paper)['repository'];

        self::assertSame('https://hal.science/hal-1v1', $repository['doc_url']);
        self::assertSame('https://hal.science/hal-1v1/document', $repository['paper_url']);
    }

    public function testJsonDocumentUsesTheGeneralPageOfAnEprintPaper(): void
    {
        $paper = $this->insertVersion(1, '2026/1614/20260910:123652', self::EPRINT_REPO_ID, '2020-01-01');

        self::assertSame(
            'https://eprint.iacr.org/2026/1614',
            $this->currentVersionOfJsonDocument($paper)['repository']['doc_url']
        );
    }

    private function insertVersion(float $version, string $identifier, int|string $repoId, string $date): Episciences_Paper
    {
        $this->db?->insert(T_PAPERS, [
            'PAPERID' => self::PAPER_ID,
            'RVID' => self::JOURNAL_ID,
            'UID' => 1,
            'STATUS' => Episciences_Paper::STATUS_SUBMITTED,
            'IDENTIFIER' => $identifier,
            'VERSION' => $version,
            'REPOID' => $repoId,
            'RECORD' => self::RECORD,
            'WHEN' => $date . ' 00:00:00',
            'SUBMISSION_DATE' => '2020-01-01 00:00:00',
        ]);

        $row = $this->db?->fetchRow(
            $this->db->select()->from(T_PAPERS)->where('DOCID = ?', (int)$this->db->lastInsertId())
        );
        self::assertIsArray($row);

        return new Episciences_Paper($row);
    }

    /**
     * @return array<string, mixed>
     */
    private function currentVersionOfJsonDocument(Episciences_Paper $paper): array
    {
        $json = $paper->toJson();
        self::assertIsString($json);
        $document = json_decode($json, true, 512, JSON_THROW_ON_ERROR);

        return $document['database']['current'];
    }

    private function resetRepositoriesCache(): void
    {
        (new ReflectionProperty(Episciences_Repositories::class, '_repositories'))->setValue(null, []);
    }
}
