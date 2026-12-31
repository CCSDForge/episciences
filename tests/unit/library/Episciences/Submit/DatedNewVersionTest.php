<?php

declare(strict_types=1);

namespace unit\library\Episciences\Submit;

use Episciences_Paper;
use Episciences_Repositories;
use Episciences_Repositories_DatedVersionSpy_Hooks;
use Episciences_Submit;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Zend_Db_Adapter_Abstract;
use Zend_Db_Table_Abstract;

/**
 * Search of a document of a repository that versions by date-time (Cryptology ePrint): the form gives no version
 * number, the version is deduced from the one the author answers.
 * Rows are inserted in a transaction that is rolled back after each test.
 */
final class DatedNewVersionTest extends TestCase
{
    private const SPY_REPO_ID = 9998;
    private const CONCEPT_IDENTIFIER = '2099/001';
    private const FIRST_DATE = '20240101:000000';
    private const SECOND_DATE = '20250101:000000';
    private const THIRD_DATE = '20260101:000000';

    private Zend_Db_Adapter_Abstract $db;

    /** @var array<mixed> */
    private array $previousRepositories;

    public static function setUpBeforeClass(): void
    {
        require_once dirname(__DIR__, 3) . '/modules/support/DatedVersionSpyHooks.php';
    }

    protected function setUp(): void
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        if (!$db instanceof Zend_Db_Adapter_Abstract) {
            self::markTestSkipped('No database adapter available.');
        }

        $repositories = new ReflectionProperty(Episciences_Repositories::class, '_repositories');
        $this->previousRepositories = $repositories->getValue();
        $repositories->setValue(null, [
            (int)Episciences_Repositories::EPISCIENCES_REPO_ID => [
                Episciences_Repositories::REPO_LABEL => 'Episciences',
                Episciences_Repositories::REPO_TYPE => Episciences_Repositories::TYPE_PAPERS_REPOSITORY,
            ],
            self::SPY_REPO_ID => [
                Episciences_Repositories::REPO_LABEL => 'Dated Version Spy',
                Episciences_Repositories::REPO_TYPE => Episciences_Repositories::TYPE_PAPERS_REPOSITORY,
                Episciences_Repositories::REPO_BASEURL => 'https://repository.test/oai',
                Episciences_Repositories::REPO_IDENTIFIER => 'oai:repository.test:%%ID',
            ],
        ]);
        Episciences_Repositories_DatedVersionSpy_Hooks::$record = [];

        $this->db = $db;
        $this->db->beginTransaction();
    }

    protected function tearDown(): void
    {
        if (!isset($this->db)) {
            return;
        }

        $this->db->rollBack();
        Episciences_Repositories_DatedVersionSpy_Hooks::$record = [];
        (new ReflectionProperty(Episciences_Repositories::class, '_repositories'))->setValue(null, $this->previousRepositories);
    }

    /**
     * @return iterable<string, array{list<array{float, ?string}>, string, float}>
     */
    public static function acceptedVersionProvider(): iterable
    {
        yield 'first version' => [[[1.0, self::FIRST_DATE]], self::SECOND_DATE, 2.0];
        yield 'second version' => [[[1.0, self::FIRST_DATE], [2.0, self::SECOND_DATE]], self::THIRD_DATE, 3.0];
        yield 'second version, the first one was replaced' => [[[2.0, self::FIRST_DATE]], self::SECOND_DATE, 3.0];
        yield 'temporary version of the first version' => [[[1.0, self::FIRST_DATE], [1.01, null]], self::SECOND_DATE, 2.0];
        yield 'temporary version of the second version' => [
            [[1.0, self::FIRST_DATE], [2.0, self::SECOND_DATE], [2.01, null]], self::THIRD_DATE, 3.0,
        ];
    }

    /**
     * @param list<array{float, ?string}> $versions version number and date, null for a temporary version
     */
    #[DataProvider('acceptedVersionProvider')]
    public function testNewerDocumentAnsweringTheLatestVersionIsTheNextVersion(array $versions, string $date, float $expected): void
    {
        $result = $this->search($date, $this->insertVersions($versions));

        self::assertSame(1, $result['status'] ?? null, $this->describe($result));
        self::assertEquals($expected, $result['hookVersion']);
        self::assertArrayNotHasKey('newVerErrors', $result);
    }

    /**
     * @return iterable<string, array{list<array{float, ?string}>, string}>
     */
    public static function refusedVersionProvider(): iterable
    {
        yield 'same document as the first version' => [[[1.0, self::FIRST_DATE]], self::FIRST_DATE];
        yield 'older than the first version' => [[[1.0, self::SECOND_DATE]], self::FIRST_DATE];
        yield 'same document as the second version' => [
            [[1.0, self::FIRST_DATE], [2.0, self::SECOND_DATE]], self::SECOND_DATE,
        ];
        yield 'older than the second version' => [[[1.0, self::FIRST_DATE], [2.0, self::THIRD_DATE]], self::SECOND_DATE];
    }

    /**
     * @param list<array{float, ?string}> $versions
     */
    #[DataProvider('refusedVersionProvider')]
    public function testDocumentNotNewerThanTheAnsweredVersionIsReportedAsSubmitted(array $versions, string $date): void
    {
        $result = $this->search($date, $this->insertVersions($versions));

        self::assertSame(2, $result['status'] ?? null, $this->describe($result));
    }

    public function testAnotherDocumentIsRefusedAsANewVersion(): void
    {
        $docId = $this->insertVersions([[1.0, self::FIRST_DATE]]);

        $result = $this->search(self::SECOND_DATE, $docId, '2099/002');

        self::assertSame(0, $result['status'] ?? null, $this->describe($result));
    }

    public function testDocumentFoundWithTheFirstSubmissionFormIsReportedAsSubmitted(): void
    {
        $this->insertVersions([[1.0, self::FIRST_DATE], [2.0, self::SECOND_DATE]]);

        $result = $this->search(self::THIRD_DATE, null);

        self::assertSame(2, $result['status'] ?? null, $this->describe($result));
    }

    /**
     * @return array<string, mixed>
     */
    private function search(string $date, ?int $answeredDocId, string $identifier = self::CONCEPT_IDENTIFIER): array
    {
        Episciences_Repositories_DatedVersionSpy_Hooks::$record = [
            'record' => '<record/>',
            'update' => $date,
            'conceptIdentifier' => $identifier,
        ];
        $version = 1.0; // given by the controller when the form has no version field

        return Episciences_Submit::getDoc(self::SPY_REPO_ID, $identifier, $version, $answeredDocId, true, RVID);
    }

    /**
     * @param list<array{float, ?string}> $versions from the oldest to the latest, which waits for a revision
     * @return int docid of the latest version
     */
    private function insertVersions(array $versions): int
    {
        $paperId = $docId = 0;

        foreach ($versions as $index => [$version, $date]) {
            $isTmp = $date === null;
            $isLatest = $index === array_key_last($versions);
            $this->db->insert(T_PAPERS, [
                'PAPERID' => $paperId,
                'RVID' => RVID,
                'UID' => 4242,
                'STATUS' => $isLatest ? Episciences_Paper::STATUS_WAITING_FOR_MINOR_REVISION : Episciences_Paper::STATUS_OBSOLETE,
                'IDENTIFIER' => $isTmp ? $paperId . '/file.pdf' : self::CONCEPT_IDENTIFIER . '/' . $date,
                'CONCEPT_IDENTIFIER' => self::CONCEPT_IDENTIFIER,
                'VERSION' => $version,
                'REPOID' => $isTmp ? (int)Episciences_Repositories::EPISCIENCES_REPO_ID : self::SPY_REPO_ID,
                'RECORD' => '<record/>',
                'WHEN' => sprintf('2026-01-%02d 00:00:00', $index + 1),
                'SUBMISSION_DATE' => '2026-01-01 00:00:00',
            ]);
            $docId = (int)$this->db->lastInsertId();

            if ($paperId === 0) {
                $paperId = $docId;
                $this->db->update(T_PAPERS, ['PAPERID' => $paperId], ['DOCID = ?' => $docId]);
            }
        }

        return $docId;
    }

    /**
     * @param array<string, mixed> $result
     */
    private function describe(array $result): string
    {
        return (string)json_encode($result, JSON_PARTIAL_OUTPUT_ON_ERROR);
    }
}
