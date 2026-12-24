<?php

declare(strict_types=1);

namespace unit\modules\journal\controllers;

use Episciences\Security\AccessLog;
use Episciences_Acl;
use Episciences_Paper;
use Episciences_Rating_Report;
use Episciences_Repositories;
use Episciences_Review;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionProperty;
use unit\library\Episciences\Security\SecurityLogCaptureTrait;
use unit\modules\ControllerTestCase;
use unit\modules\support\DispatchResult;
use Zend_Controller_Request_HttpTestCase;
use Zend_Controller_Response_HttpTestCase;
use Zend_Registry;

require_once dirname(__DIR__, 3) . '/library/Episciences/Security/SecurityLogCaptureTrait.php';

/**
 * Files read from FileController: repository files of a paper (oafiles), rating report attachments (report) and
 * mail attachments (attachments). Papers and reports are read from the programmed database rows; the file
 * delivery, the remote download and the page rendering are recorded.
 */
final class FileControllerJournalFilesTest extends ControllerTestCase
{
    use SecurityLogCaptureTrait;

    public const int UID = 4242;
    private const int DOCID = 12;
    private const int REPORT_ID = 7;
    private const int OTHER_RVID = RVID + 1000;
    /** Repository whose files are listed by the journal (see Episciences_Repositories::hasFilesEnrichment()) */
    private const int FILES_REPOID = 4;

    /** @var list<string> */
    public static array $rendered = [];
    /** @var list<array{string, string, bool}> */
    public static array $loaded = [];
    /** @var list<string> */
    public static array $opened = [];
    /** @var list<array{string, string}> */
    public static array $resolved = [];
    /** @var list<int> */
    public static array $permissionChecks = [];

    private int $paperRvid = RVID;
    private bool $reportExists = true;
    private bool $hadMetadataSources = false;
    private mixed $originalMetadataSources = null;

    public static function setUpBeforeClass(): void
    {
        self::loadController('journal', 'FileController');
    }

    protected function setUp(): void
    {
        self::$rendered = [];
        self::$loaded = [];
        self::$opened = [];
        self::$resolved = [];
        self::$permissionChecks = [];
        $this->givenJournal();
        $this->givenRepositories();

        $this->db->respondTo('/FROM `PAPERS`/', function (string $sql): array {
            if (!str_contains($sql, 'DOCID = ' . self::DOCID) || !$this->journalFilterMatches($sql)) {
                return [];
            }

            return [$this->paperRow()];
        });
        $this->db->respondTo('/FROM `REVIEWER_REPORT`/', fn(string $sql): array => $this->reportExists && str_contains($sql, 'ID = ' . self::REPORT_ID)
            ? [['ID' => self::REPORT_ID, 'UID' => self::UID, 'DOCID' => self::DOCID, 'STATUS' => Episciences_Rating_Report::STATUS_COMPLETED]]
            : []);
        $this->db->respondTo('/FROM `paper_files`/', [[
            'id' => 1,
            'doc_id' => self::DOCID,
            'file_name' => 'article.pdf',
            'file_type' => 'pdf',
            'self_link' => 'https://repository.example.org/article.pdf',
            'source' => self::FILES_REPOID,
        ]]);
    }

    protected function tearDown(): void
    {
        $registry = Zend_Registry::getInstance();
        if ($this->hadMetadataSources) {
            $registry->set('metadataSources', $this->originalMetadataSources);
        } elseif ($registry->isRegistered('metadataSources')) {
            $registry->offsetUnset('metadataSources');
        }
        self::resetRepositoriesCache();
        parent::tearDown();
    }

    // repository files of a paper (oafiles)

    public function testRepositoryFileOfAJournalPaperGoesThroughThePaperAccessCheck(): void
    {
        $result = $this->dispatchFile('oafiles', ['docId' => (string)self::DOCID, 'filename' => 'article', 'first-extension' => 'pdf']);

        self::assertSame([self::DOCID], self::$permissionChecks);
        self::assertSame('remote content', $result->output);
        self::assertSame([], $this->loggedEvents());
    }

    /**
     * @return iterable<string, array{int, int}> paper id, journal of the paper
     */
    public static function papersOutsideTheJournal(): iterable
    {
        yield 'unknown paper' => [999, RVID];
        yield 'paper of another journal' => [self::DOCID, self::OTHER_RVID];
    }

    #[DataProvider('papersOutsideTheJournal')]
    public function testRepositoryFileOfAPaperOutsideTheJournalIsNotFound(int $docId, int $paperRvid): void
    {
        $this->paperRvid = $paperRvid;

        $result = $this->dispatchFile('oafiles', ['docId' => (string)$docId, 'filename' => 'article', 'first-extension' => 'pdf']);

        self::assertSame(404, $result->statusCode());
        self::assertSame(['index/notfound.phtml'], self::$rendered);
        self::assertSame([], self::$permissionChecks);
        self::assertSame([[AccessLog::NOT_FOUND_MASKED, 'paper_not_in_journal', $docId]], $this->loggedEvents('reason', 'docid'));
        $paperSelects = $this->selectsFrom('PAPERS');
        self::assertCount(1, $paperSelects);
        self::assertStringContainsString('RVID = ' . RVID, $paperSelects[0]);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function invalidRepositoryFileRequests(): iterable
    {
        $valid = ['docId' => (string)self::DOCID, 'filename' => 'article', 'first-extension' => 'pdf'];

        yield 'missing paper id' => [array_diff_key($valid, ['docId' => true])];
        yield 'zero paper id' => [['docId' => '0'] + $valid];
        yield 'negative paper id' => [['docId' => '-' . self::DOCID] + $valid];
        yield 'paper id list' => [['docId' => [(string)self::DOCID]] + $valid];
        yield 'file name list' => [['filename' => ['article']] + $valid];
        yield 'missing extension' => [array_diff_key($valid, ['first-extension' => true])];
        yield 'extension list' => [['first-extension' => ['pdf']] + $valid];
        yield 'second extension list' => [$valid + ['latest-extension' => ['gz']]];
    }

    /**
     * @param array<string, mixed> $params
     */
    #[DataProvider('invalidRepositoryFileRequests')]
    public function testInvalidRepositoryFileRequestIsNotFound(array $params): void
    {
        $result = $this->dispatchFile('oafiles', $params);

        self::assertSame(404, $result->statusCode());
        self::assertSame(['index/notfound.phtml'], self::$rendered);
        self::assertSame([], $this->selectsFrom('PAPERS'));
        self::assertSame([], self::$permissionChecks);
    }

    // rating report attachments (report)

    public function testReportAttachmentIsGivenToItsReviewer(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_REVIEWER], self::UID);

        $this->dispatchFile('report', ['id' => (string)self::REPORT_ID, 'filename' => 'review', 'extension' => 'pdf']);

        self::assertSame([[REVIEW_FILES_PATH . self::DOCID . '/reports/' . self::UID, 'review.pdf']], self::$resolved);
        self::assertSame(['resolved:review.pdf'], self::$opened);
        self::assertSame([], $this->loggedEvents());
        $paperSelects = $this->selectsFrom('PAPERS');
        self::assertNotEmpty($paperSelects);
        self::assertStringContainsString('RVID = ' . RVID, $paperSelects[0]);
    }

    public function testReportOfAPaperOfAnotherJournalIsAnsweredAsAnUnknownReport(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_REVIEWER], self::UID);
        $request = ['id' => (string)self::REPORT_ID, 'filename' => 'review', 'extension' => 'pdf'];

        $this->paperRvid = self::OTHER_RVID;
        $foreign = $this->dispatchFile('report', $request);
        $foreignEvents = $this->loggedEvents();

        $this->paperRvid = RVID;
        $this->reportExists = false;
        $this->captureSecurityLog();
        $unknown = $this->dispatchFile('report', $request);

        self::assertSame(404, $foreign->statusCode());
        self::assertSame(404, $unknown->statusCode());
        self::assertSame([[AccessLog::NOT_FOUND_MASKED, 'report_not_in_journal']], $foreignEvents);
        self::assertSame($foreignEvents, $this->loggedEvents());
        self::assertSame(['error/error.phtml', 'error/error.phtml'], self::$rendered);
        self::assertSame([], self::$opened);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function invalidReportRequests(): iterable
    {
        $valid = ['id' => (string)self::REPORT_ID, 'filename' => 'review', 'extension' => 'pdf'];

        yield 'missing report id' => [array_diff_key($valid, ['id' => true])];
        yield 'zero report id' => [['id' => '0'] + $valid];
        yield 'report id list' => [['id' => [(string)self::REPORT_ID]] + $valid];
        yield 'file name list' => [['filename' => ['review']] + $valid];
        yield 'missing extension' => [array_diff_key($valid, ['extension' => true])];
    }

    /**
     * @param array<string, mixed> $params
     */
    #[DataProvider('invalidReportRequests')]
    public function testInvalidReportRequestIsNotFound(array $params): void
    {
        $this->logInAs([Episciences_Acl::ROLE_REVIEWER], self::UID);

        $result = $this->dispatchFile('report', $params);

        self::assertSame(404, $result->statusCode());
        self::assertSame(['error/error.phtml'], self::$rendered);
        self::assertSame([], $this->selectsFrom('REVIEWER_REPORT'));
        self::assertSame([], self::$opened);
    }

    // mail attachments (attachments)

    /**
     * @return iterable<string, array{array<string, mixed>, string, string}>
     */
    public static function attachmentRequests(): iterable
    {
        yield 'mailing' => [['sub_directories' => 'mailing/0a/1b/2c/3d/4e/5f/'], '/mailing/0a/1b/2c/3d/4e/5f/letter.pdf', 'attachments/mailing/0a/1b/2c/3d/4e/5f/letter.pdf'];
        yield 'paper' => [['sub_directories' => self::DOCID . '/0a/1b/2c/3d/4e/5f/'], '/' . self::DOCID . '/0a/1b/2c/3d/4e/5f/letter.pdf', 'attachments/' . self::DOCID . '/0a/1b/2c/3d/4e/5f/letter.pdf'];
        yield 'no sub-directory' => [[], '//letter.pdf', 'attachments/letter.pdf'];
    }

    /**
     * @param array<string, mixed> $params
     * @param string $loggedPath path of the file in the mail log
     */
    #[DataProvider('attachmentRequests')]
    public function testAttachmentIsReadFromTheAttachmentsDirectory(array $params, string $relativePath, string $loggedPath): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        // A mail of the journal history carries the file
        $this->db
            ->respondTo('/FROM `MAIL_LOG` WHERE \\(RVID = ' . RVID . '\\) AND \\(FILES LIKE /', [['ID' => '5', 'DOCID' => null, 'FILES' => json_encode([$loggedPath])]])
            ->respondTo('/^SELECT COUNT\\(\\*\\) FROM `MAIL_LOG`/', [['COUNT(*)' => '1']]);

        $this->dispatchFile('attachments', $params + ['filename' => 'letter', 'extension' => 'pdf']);

        self::assertSame([[REVIEW_FILES_PATH . 'attachments', $relativePath, true]], self::$loaded);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function invalidAttachmentRequests(): iterable
    {
        $valid = ['sub_directories' => 'mailing/0a/1b/2c/3d/4e/5f/', 'filename' => 'letter', 'extension' => 'pdf'];

        yield 'sub-directory list' => [['sub_directories' => ['mailing']] + $valid];
        yield 'missing file name' => [array_diff_key($valid, ['filename' => true])];
        yield 'file name list' => [['filename' => ['letter']] + $valid];
        yield 'missing extension' => [array_diff_key($valid, ['extension' => true])];
        yield 'extension list' => [['extension' => ['pdf']] + $valid];
    }

    /**
     * @param array<string, mixed> $params
     */
    #[DataProvider('invalidAttachmentRequests')]
    public function testInvalidAttachmentRequestIsNotFound(array $params): void
    {
        $this->logInAs([Episciences_Acl::ROLE_MEMBER]);

        $result = $this->dispatchFile('attachments', $params);

        self::assertSame(404, $result->statusCode());
        self::assertSame([], self::$loaded);
    }

    public function testAttachmentsRequireASignedInUser(): void
    {
        $result = $this->dispatchFile('attachments', ['sub_directories' => 'mailing/0a/1b/2c/3d/4e/5f/', 'filename' => 'letter', 'extension' => 'pdf']);

        self::assertSame(403, $result->statusCode());
        self::assertSame([], self::$loaded);
    }

    /**
     * @param array<string, mixed> $params
     */
    private function dispatchFile(string $action, array $params): DispatchResult
    {
        return $this->dispatch($this->controllerClass(), $action, $this->getRequest([], $params));
    }

    /**
     * FileController whose rendering, file delivery, remote download, statistics and paper access check are recorded
     *
     * @return class-string<\FileController>
     */
    private function controllerClass(): string
    {
        $controller = new class (new Zend_Controller_Request_HttpTestCase(), new Zend_Controller_Response_HttpTestCase()) extends \FileController {
            public function renderScript($script, $name = null): void
            {
                FileControllerJournalFilesTest::$rendered[] = $script;
            }

            protected function loadFile(string $baseDir, string $relativePath, bool $forceDownload = false): void
            {
                FileControllerJournalFilesTest::$loaded[] = [$baseDir, $relativePath, $forceDownload];
            }

            protected function resolveSafePath(string $baseDir, string $relativePath): ?string
            {
                FileControllerJournalFilesTest::$resolved[] = [$baseDir, $relativePath];
                return 'resolved:' . $relativePath;
            }

            protected function openFile(string $file, bool $forceDownload = false): void
            {
                FileControllerJournalFilesTest::$opened[] = $file;
            }

            protected function redirectsIfHaveNotEnoughPermissions(Episciences_Paper $paper): void
            {
                FileControllerJournalFilesTest::$permissionChecks[] = $paper->getDocid();
            }

            protected function getMainDocumentContent(Episciences_Paper $paper, string $url): ?string
            {
                return 'remote content';
            }

            protected function updatePaperStats(Episciences_Paper $paper, string $consultType = \Episciences_Paper_Visits::CONSULT_TYPE_NOTICE): void
            {
            }

            public static function isConflictDetected(Episciences_Paper $paper, Episciences_Review $journal = null): bool
            {
                return false;
            }
        };

        return $controller::class;
    }

    /**
     * @return list<string>
     */
    private function selectsFrom(string $table): array
    {
        return array_values(array_filter($this->db->selects(), static fn(string $sql): bool => str_contains($sql, 'FROM `' . $table . '`')));
    }

    /**
     * A query restricted to a journal only finds the papers of that journal
     */
    private function journalFilterMatches(string $sql): bool
    {
        if (preg_match('/RVID = (\d+)/', $sql, $matches) !== 1) {
            return true;
        }

        return (int)$matches[1] === $this->paperRvid;
    }

    /**
     * @return array<string, mixed>
     */
    private function paperRow(): array
    {
        return [
            'DOCID' => self::DOCID,
            'PAPERID' => self::DOCID,
            'RVID' => $this->paperRvid,
            'VID' => 0,
            'SID' => 0,
            'UID' => 99,
            'STATUS' => Episciences_Paper::STATUS_PUBLISHED,
            'VERSION' => 1,
            'IDENTIFIER' => '1234',
            'REPOID' => self::FILES_REPOID,
            'FLAG' => 'submitted',
            'WHEN' => '2026-01-01 00:00:00',
            'SUBMISSION_DATE' => '2026-01-01 00:00:00',
            'MODIFICATION_DATE' => '2026-01-01 00:00:00',
        ];
    }

    /**
     * Registers the repository whose files are listed, independently of the repositories of the test database.
     */
    private function givenRepositories(): void
    {
        $registry = Zend_Registry::getInstance();
        $this->hadMetadataSources = $registry->isRegistered('metadataSources');
        $this->originalMetadataSources = $this->hadMetadataSources ? $registry->get('metadataSources') : null;
        Zend_Registry::set('metadataSources', [
            self::FILES_REPOID => [
                'id' => (string)self::FILES_REPOID,
                'name' => 'Zenodo',
                'type' => Episciences_Repositories::TYPE_PAPERS_REPOSITORY,
                'status' => '1',
                'identifier' => 'oai:zenodo.org:%%ID',
                'base_url' => null,
                'doi_prefix' => '10.5281',
                'api_url' => 'https://zenodo.org/api/',
                'doc_url' => 'https://zenodo.org/record/%%ID',
                'paper_url' => '',
            ],
        ]);
        self::resetRepositoriesCache();
    }

    private static function resetRepositoriesCache(): void
    {
        (new ReflectionProperty(Episciences_Repositories::class, '_repositories'))->setValue(null, []);
    }
}
