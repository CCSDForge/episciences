<?php

declare(strict_types=1);

namespace unit\modules\journal\controllers;

use Episciences\AppRegistry;
use Episciences\Security\AccessLog;
use Episciences_Acl;
use Episciences_Auth;
use Episciences_Paper;
use Episciences_Review;
use FileController;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use RuntimeException;
use unit\library\Episciences\Security\SecurityLogCaptureTrait;
use unit\modules\ControllerTestCase;
use unit\modules\support\DispatchResult;
use Zend_Controller_Front;
use Zend_Controller_Request_HttpTestCase;
use Zend_Controller_Response_HttpTestCase;
use Zend_Db_Statement_Exception;

require_once dirname(__DIR__, 3) . '/library/Episciences/Security/SecurityLogCaptureTrait.php';

/**
 * FileController::attachmentsAction(): a mail attachment is given to the user writing the mail (attachments
 * directory of their session), or when a mail of the journal carrying exactly this file is in their mail
 * history or concerns a paper they manage. Otherwise the answer is the one of a missing file.
 *
 * The action runs for real: the mail log and the history are read from programmed rows; the journal, the
 * paper and the file delivery are stubbed.
 */
final class FileControllerMailAttachmentTest extends ControllerTestCase
{
    use SecurityLogCaptureTrait;

    private const string DIRECTORIES = 'mailing/0a/1b/2c/3d/4e/5f/';
    private const string FILE_PATH = 'attachments/mailing/0a/1b/2c/3d/4e/5f/notes.pdf';
    private const int MAIL_ID = 5;
    private const int DOCID = 12;

    /** Paper returned by the controller under test, null for an unknown paper */
    public static ?Episciences_Paper $paper = null;
    /** Journal returned by the controller under test */
    public static ?Episciences_Review $journal = null;
    /** @var list<array{string, string}> files delivered by the controller under test */
    public static array $delivered = [];
    /** @var list<int> papers looked up by the controller under test */
    public static array $lookedUp = [];

    protected function setUp(): void
    {
        self::loadController('journal', 'FileController');
        self::$paper = null;
        self::$delivered = [];
        self::$lookedUp = [];
        self::$journal = $this->journal([]);

        // The answer to a missing file is a redirection assembled on the default route
        $router = Zend_Controller_Front::getInstance()->getRouter();
        if (!$router->hasRoute('default')) {
            $router->addDefaultRoutes();
        }
    }

    /**
     * @param array<string, mixed> $settings
     */
    private function journal(array $settings): Episciences_Review
    {
        $journal = $this->createMock(Episciences_Review::class);
        $journal->method('getSettings')->willReturn($settings);
        $journal->method('getSetting')->willReturnCallback(static fn(string $name): mixed => $settings[$name] ?? null);
        $journal->method('getRvid')->willReturn(RVID);

        return $journal;
    }

    /**
     * @param array{rvid?: int, owner?: bool, assigned?: bool, deleted?: bool, removed?: bool} $state
     */
    private function givenPaper(array $state = []): void
    {
        $paper = $this->createMock(Episciences_Paper::class);
        $paper->method('getRvid')->willReturn($state['rvid'] ?? RVID);
        $paper->method('getDocid')->willReturn(self::DOCID);
        $paper->method('isOwner')->willReturn($state['owner'] ?? false);
        $paper->method('isCoauthor')->willReturn($state['coAuthor'] ?? false);
        $paper->method('isCoAuthorOfAnyVersion')->willReturn($state['coAuthor'] ?? false);
        $paper->method('isOwnerOrCoAuthor')->willReturn(($state['owner'] ?? false) || ($state['coAuthor'] ?? false));
        $paper->method('isOwnerOrCoAuthorOfAnyVersion')->willReturn(($state['owner'] ?? false) || ($state['coAuthor'] ?? false));
        $paper->method('isAssignedEditorOrCopyEditor')->willReturn($state['assigned'] ?? false);
        $paper->method('isDeleted')->willReturn($state['deleted'] ?? false);
        $paper->method('isRemoved')->willReturn($state['removed'] ?? false);
        self::$paper = $paper;
    }

    /**
     * @param list<string> $files
     */
    private function givenMailLogEntry(array $files, ?int $docId = null, string $restriction = ''): void
    {
        $this->db->respondTo('/FROM `MAIL_LOG` WHERE \(RVID = ' . RVID . '\) AND \(FILES LIKE .*' . $restriction . '/', [[
            'ID' => (string)self::MAIL_ID,
            'DOCID' => $docId === null ? null : (string)$docId,
            'FILES' => json_encode($files),
        ]]);
    }

    private function givenMailInHistory(bool $isInHistory): void
    {
        $this->db->respondTo(
            '/^SELECT COUNT\(\*\) FROM `MAIL_LOG` WHERE .*\(ID = ' . self::MAIL_ID . '\)/',
            [['COUNT(*)' => $isInHistory ? '1' : '0']]
        );
    }

    private function controllerClass(): string
    {
        $controller = new class (new Zend_Controller_Request_HttpTestCase(), new Zend_Controller_Response_HttpTestCase()) extends FileController {
            protected function findPaper(int $docId): ?Episciences_Paper
            {
                FileControllerMailAttachmentTest::$lookedUp[] = $docId;
                return FileControllerMailAttachmentTest::$paper;
            }

            protected function findJournal(): Episciences_Review
            {
                return FileControllerMailAttachmentTest::$journal ?? throw new RuntimeException('no journal');
            }

            protected function loadFile(string $baseDir, string $relativePath, bool $forceDownload = false): void
            {
                FileControllerMailAttachmentTest::$delivered[] = [$baseDir, $relativePath];
            }
        };

        return $controller::class;
    }

    private function requestAttachment(string $directories = self::DIRECTORIES, string $controllerClass = ''): DispatchResult
    {
        $request = $this->getRequest([], ['sub_directories' => $directories, 'filename' => 'notes', 'extension' => 'pdf']);

        return $this->dispatch($controllerClass === '' ? $this->controllerClass() : $controllerClass, 'attachments', $request);
    }

    private function assertDelivered(): void
    {
        self::assertSame([[REVIEW_FILES_PATH . 'attachments', '/mailing/0a/1b/2c/3d/4e/5f/notes.pdf']], self::$delivered);
        self::assertSame([], $this->securityLogRecords());
    }

    private function assertAnsweredAsMissing(DispatchResult $result): void
    {
        self::assertSame([], self::$delivered);
        self::assertSame('/index/notfound/' . PREFIX_ROUTE . '/' . RVCODE, $result->redirectUrl());
        self::assertSame([[AccessLog::NOT_FOUND_MASKED, 'mail_attachment_access']], $this->loggedEvents());
    }

    /**
     * @return list<string>
     */
    private function mailLogSelects(): array
    {
        return array_values(array_filter($this->db->selects(), static fn(string $sql): bool => str_contains($sql, '`MAIL_LOG`')));
    }

    public function testFileOfTheCurrentAttachmentsDirectoryIsGiven(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_MEMBER]);
        Episciences_Auth::setCurrentAttachmentsPathInSession(REVIEW_FILES_PATH . 'attachments/' . self::DIRECTORIES);

        $this->requestAttachment();

        $this->assertDelivered();
        self::assertSame([], $this->mailLogSelects());
    }

    public function testRepeatedSlashesOfTheRouteAreTheSameDirectory(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_MEMBER]);
        Episciences_Auth::setCurrentAttachmentsPathInSession(REVIEW_FILES_PATH . 'attachments/' . self::DIRECTORIES);

        $this->requestAttachment('mailing//0a/1b/2c/3d/4e/5f/');

        self::assertCount(1, self::$delivered);
    }

    public function testFileOfAnotherAttachmentsDirectoryIsAnsweredAsMissing(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_MEMBER]);
        Episciences_Auth::setCurrentAttachmentsPathInSession(REVIEW_FILES_PATH . 'attachments/mailing/aa/bb/cc/dd/ee/ff/');

        $result = $this->requestAttachment();

        $this->assertAnsweredAsMissing($result);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function relativeSegmentDirectories(): array
    {
        return [
            'parent segment' => [self::DIRECTORIES . '../../../../../../aa/bb/cc/dd/ee/ff/'],
            'current segment' => [self::DIRECTORIES . './'],
            'backslash' => [self::DIRECTORIES . '..\\'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('relativeSegmentDirectories')]
    public function testCurrentAttachmentsDirectoryHasPlainNamesOnly(string $directories): void
    {
        $this->logInAs([Episciences_Acl::ROLE_MEMBER]);
        Episciences_Auth::setCurrentAttachmentsPathInSession(REVIEW_FILES_PATH . 'attachments/' . self::DIRECTORIES);

        $result = $this->requestAttachment($directories);

        $this->assertAnsweredAsMissing($result);
    }

    public function testAttachmentsRootInSessionGivesNoFile(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_MEMBER]);
        Episciences_Auth::setCurrentAttachmentsPathInSession(REVIEW_FILES_PATH . 'attachments/');

        $result = $this->requestAttachment();

        $this->assertAnsweredAsMissing($result);
    }

    public function testAttachmentOfAMailOfTheHistoryIsGiven(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $this->givenMailLogEntry([self::FILE_PATH]);
        $this->givenMailInHistory(true);

        $this->requestAttachment();

        $this->assertDelivered();
        $lookup = $this->mailLogSelects()[0];
        self::assertStringContainsString('(RVID = ' . RVID . ')', $lookup);
        self::assertStringContainsString("FILES LIKE '%attachments\\\\\\\\/mailing\\\\\\\\/0a", $lookup);
    }

    public function testMailHistoryRequiresAMailHistoryRole(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_MEMBER]);
        $this->givenMailLogEntry([self::FILE_PATH]);
        $this->givenMailInHistory(true);

        $result = $this->requestAttachment();

        $this->assertAnsweredAsMissing($result);
        self::assertSame([], $this->mailLogSelects(), 'the mail log is not searched');
    }

    public function testMailLogLookupMatchesTheFileNameLiterally(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $request = $this->getRequest([], ['sub_directories' => self::DIRECTORIES, 'filename' => 'a_b%c', 'extension' => 'pdf']);

        $this->dispatch($this->controllerClass(), 'attachments', $request);

        self::assertStringContainsString('a\\\\_b\\\\%c.pdf%', $this->mailLogSelects()[0]);
    }

    public function testAttachmentOfAMailOutOfTheHistoryIsAnsweredAsMissing(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_EDITOR]);
        $this->givenMailLogEntry([self::FILE_PATH]);
        $this->givenMailInHistory(false);

        $result = $this->requestAttachment();

        $this->assertAnsweredAsMissing($result);
    }

    public function testOnlyAFileListedByTheMailIsGiven(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $this->givenMailLogEntry([self::FILE_PATH . '.old', 'attachments/mailing/0a/1b/2c/3d/4e/5f/other-notes.pdf']);
        $this->givenMailInHistory(true);

        $result = $this->requestAttachment();

        $this->assertAnsweredAsMissing($result);
    }

    public function testAttachmentOfAMailOfAManagedPaperIsGiven(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_EDITOR]);
        self::$journal = $this->journal([Episciences_Review::SETTING_ENCAPSULATE_EDITORS => '1']);
        $this->givenMailLogEntry([self::FILE_PATH], self::DOCID);
        $this->givenMailInHistory(false);
        $this->givenPaper(['assigned' => true]);

        $this->requestAttachment();

        $this->assertDelivered();
        self::assertSame([self::DOCID], self::$lookedUp);
    }

    public function testAttachmentOfAMailOfAPaperManagedByOthersIsAnsweredAsMissing(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_EDITOR]);
        self::$journal = $this->journal([Episciences_Review::SETTING_ENCAPSULATE_EDITORS => '1']);
        $this->givenMailLogEntry([self::FILE_PATH], self::DOCID);
        $this->givenMailInHistory(false);
        $this->givenPaper();

        $result = $this->requestAttachment();

        $this->assertAnsweredAsMissing($result);
    }

    public function testAttachmentOfAMailOfAnOwnSubmissionIsAnsweredAsMissing(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $this->givenMailLogEntry([self::FILE_PATH], self::DOCID);
        $this->givenMailInHistory(false);
        $this->givenPaper(['owner' => true]);

        $result = $this->requestAttachment();

        $this->assertAnsweredAsMissing($result);
    }

    public function testAttachmentOfAMailOfAPaperOfAnotherJournalIsAnsweredAsMissing(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $this->givenMailLogEntry([self::FILE_PATH], self::DOCID);
        $this->givenMailInHistory(false);
        $this->givenPaper(['rvid' => RVID + 1]);

        $result = $this->requestAttachment();

        $this->assertAnsweredAsMissing($result);
    }

    public function testAttachmentOfAMailOfAnUnknownPaperIsAnsweredAsMissing(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $this->givenMailLogEntry([self::FILE_PATH], self::DOCID);
        $this->givenMailInHistory(false);

        $result = $this->requestAttachment();

        $this->assertAnsweredAsMissing($result);
    }

    public function testPaperManagementRequiresAnEditorialRole(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_REVIEWER]);
        $this->givenMailLogEntry([self::FILE_PATH], self::DOCID);
        $this->givenMailInHistory(false);
        $this->givenPaper();

        $result = $this->requestAttachment();

        $this->assertAnsweredAsMissing($result);
        self::assertSame([], self::$lookedUp);
    }

    public function testUnknownFileIsAnsweredAsMissing(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);

        $result = $this->requestAttachment();

        $this->assertAnsweredAsMissing($result);
    }

    public function testRefusedAndMissingFilesGetTheSameAnswer(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_MEMBER]);
        Episciences_Auth::setCurrentAttachmentsPathInSession(REVIEW_FILES_PATH . 'attachments/' . self::DIRECTORIES);
        $missing = $this->requestAttachment(self::DIRECTORIES, FileController::class);
        $missingFlash = $_SESSION['FlashMessenger'] ?? null;

        unset($_SESSION['FlashMessenger']);
        Episciences_Auth::resetCurrentAttachmentsPath();
        $refused = $this->requestAttachment(self::DIRECTORIES, FileController::class);

        self::assertSame('/index/notfound/' . PREFIX_ROUTE . '/' . RVCODE, $missing->redirectUrl());
        self::assertSame($missing->redirectUrl(), $refused->redirectUrl());
        self::assertSame($missing->statusCode(), $refused->statusCode());
        self::assertSame($missingFlash, $_SESSION['FlashMessenger'] ?? null);
    }

    public function testAnonymousRequestIsForbidden(): void
    {
        $result = $this->requestAttachment();

        self::assertSame(403, $result->statusCode());
        self::assertSame([], self::$delivered);
        self::assertSame([], $this->mailLogSelects());
    }

    /**
     * @return array<string, array{array{deleted?: bool, removed?: bool, owner?: bool, assigned?: bool}, bool}>
     */
    public static function closedPapers(): array
    {
        return [
            'deleted, assigned' => [['deleted' => true, 'assigned' => true], true],
            'removed, assigned' => [['removed' => true, 'assigned' => true], true],
            'deleted, managed by others' => [['deleted' => true], false],
            'deleted, own submission' => [['deleted' => true, 'assigned' => true, 'owner' => true], false],
        ];
    }

    /**
     * @param array{deleted?: bool, removed?: bool, owner?: bool, assigned?: bool} $state
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('closedPapers')]
    public function testAttachmentOfAMailOfADeletedOrRemovedPaper(array $state, bool $isGiven): void
    {
        $this->logInAs([Episciences_Acl::ROLE_EDITOR]);
        self::$journal = $this->journal([Episciences_Review::SETTING_ENCAPSULATE_EDITORS => '1']);
        $this->givenMailLogEntry([self::FILE_PATH], self::DOCID);
        $this->givenMailInHistory(false);
        $this->givenPaper($state);

        $result = $this->requestAttachment();

        $isGiven ? $this->assertDelivered() : $this->assertAnsweredAsMissing($result);
    }

    #[\PHPUnit\Framework\Attributes\TestWith([true])]
    #[\PHPUnit\Framework\Attributes\TestWith([false])]
    public function testGuestEditorReadsTheMailsOfTheirAssignedPapersOnly(bool $isAssigned): void
    {
        $this->logInAs([Episciences_Acl::ROLE_GUEST_EDITOR]);
        $this->givenMailLogEntry([self::FILE_PATH], self::DOCID);
        // Guest editors have no mail history
        $this->givenMailInHistory(true);
        $this->givenPaper(['assigned' => $isAssigned]);

        $result = $this->requestAttachment();

        $isAssigned ? $this->assertDelivered() : $this->assertAnsweredAsMissing($result);
    }

    public function testFailedCheckIsRefusedAndLogged(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $this->db->respondTo('/FROM `MAIL_LOG`/', static function (): array {
            throw new Zend_Db_Statement_Exception('Lost connection');
        });
        $handler = new TestHandler();
        // The registry is restored after each test (see ControllerTestCase)
        AppRegistry::set('appLogger', new Logger('test', [$handler]));

        $result = $this->requestAttachment();

        self::assertSame([], self::$delivered);
        self::assertSame('/index/notfound/' . PREFIX_ROUTE . '/' . RVCODE, $result->redirectUrl());
        self::assertTrue($handler->hasWarningThatContains('Mail attachment access check failed'));
        self::assertSame([], $this->securityLogRecords());
    }

    public function testManagedPaperIsCheckedBeforeTheHistory(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $this->givenMailLogEntry([self::FILE_PATH], self::DOCID);
        $this->givenPaper();

        $this->requestAttachment();

        $this->assertDelivered();
        self::assertCount(1, $this->mailLogSelects(), 'the history is not queried');
    }

    private function givenPaperDirectory(): void
    {
        $this->db->respondTo('/WHERE \(p\.DOCID = 11 OR p\.PAPERID = 11\) AND \(v\.RVID = ' . RVID . '\)/', [['DOCID' => '11'], ['DOCID' => '12']]);
        $this->givenPaper();
    }

    public function testMailsOfThePaperOfTheDirectoryAreSearchedFirst(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $this->givenPaperDirectory();
        $this->givenMailLogEntry(['attachments/11/0a/1b/2c/3d/4e/5f/notes.pdf'], self::DOCID);

        $this->requestAttachment('11/0a/1b/2c/3d/4e/5f/');

        self::assertCount(1, self::$delivered);
        self::assertCount(1, $this->mailLogSelects());
        self::assertStringContainsString('(DOCID IN (11, 12))', $this->mailLogSelects()[0]);
    }

    public function testMailOfAnotherPaperIsFoundInTheWholeMailLog(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $this->givenPaperDirectory();
        // Only answers the search which is not restricted to the documents of the directory
        $this->givenMailLogEntry(['attachments/11/0a/1b/2c/3d/4e/5f/notes.pdf'], 30, '%\'\)$');

        $this->requestAttachment('11/0a/1b/2c/3d/4e/5f/');

        self::assertCount(1, self::$delivered);
        self::assertSame([30], self::$lookedUp);
        self::assertCount(2, $this->mailLogSelects());
    }

    public function testMailsAlreadyRefusedAreNotCheckedAgain(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $this->givenPaperDirectory();
        $this->givenPaper(['owner' => true]);
        $this->givenMailLogEntry(['attachments/11/0a/1b/2c/3d/4e/5f/notes.pdf'], self::DOCID);
        $this->givenMailInHistory(false);

        $result = $this->requestAttachment('11/0a/1b/2c/3d/4e/5f/');

        $this->assertAnsweredAsMissing($result);
        self::assertSame([self::DOCID], self::$lookedUp);
        self::assertCount(3, $this->mailLogSelects(), 'two searches and one check of the history');
    }

    public function testFileNameWhichCannotBeLoggedIsNotSearched(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $request = $this->getRequest([], ['sub_directories' => self::DIRECTORIES, 'filename' => "notes\xFF", 'extension' => 'pdf']);

        $result = $this->dispatch($this->controllerClass(), 'attachments', $request);

        $this->assertAnsweredAsMissing($result);
        self::assertSame([], $this->mailLogSelects());
    }
}
