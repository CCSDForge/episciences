<?php

declare(strict_types=1);

namespace unit\modules\journal\controllers;

use Episciences\Files\UploadedFileToken;
use Episciences\Security\AccessLog;
use Episciences_Acl;
use Episciences_CommentsManager;
use Episciences_Paper;
use Episciences_Review;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use RuntimeException;
use ArrayObject;
use Zend_Controller_Request_HttpTestCase;
use Zend_Controller_Response_HttpTestCase;
use unit\library\Episciences\Security\SecurityLogCaptureTrait;
use unit\modules\ControllerTestCase;

require_once dirname(__DIR__, 3) . '/library/Episciences/Security/SecurityLogCaptureTrait.php';

/**
 * Reading (FileController::isAllowedToReadDocumentFile()), upload and removal (uploadAction(), deleteAction()) of
 * the files of a paper: the roles of the logged user on the paper, gathered for DocumentFilePolicy (see
 * DocumentFilePolicyTest for the rules themselves). The logged user is a real identity with roles; the paper, the
 * journal, the comment types and the conflict of interest answer, all read from the database, are stubbed.
 */
final class FileControllerDocumentFileAccessTest extends ControllerTestCase
{
    use SecurityLogCaptureTrait;

    private const DOCID = 12;
    private const PAPERID = 33;

    /** @var ArrayObject<int, string> data read by the controller, in order */
    private ArrayObject $lookups;

    /** Conflict of interest answer of the logged user, read by the controller under test */
    public static bool $hasConflict = false;

    /** Paper, or failure, found by the controller dispatched for an upload or a removal */
    public static Episciences_Paper|false|RuntimeException $storedPaper = false;

    /** Journal found by the controller dispatched for an upload or a removal */
    public static ?Episciences_Review $storedJournal = null;

    /** The latest version of the paper is looked up in the database (see FileController::findLatestVersion()) */
    public static bool $latestVersionFromDatabase = false;

    /** @var list<string> papers looked up by the controller dispatched for an upload or a removal */
    public static array $paperLookups = [];

    protected function setUp(): void
    {
        self::loadController('journal', 'FileController');
        self::$hasConflict = false;
        self::$storedPaper = false;
        self::$storedJournal = null;
        self::$latestVersionFromDatabase = false;
        self::$paperLookups = [];
    }

    /**
     * @param list<string> $roles
     */
    private function logInWith(array $roles = [Episciences_Acl::ROLE_MEMBER]): void
    {
        $this->logInAs($roles);
    }

    /**
     * @param array{published?: bool, author?: bool, owner?: bool, reviewer?: bool, assigned?: bool, copyEditor?: bool, rvid?: int, deleted?: bool, removed?: bool} $state
     */
    private function paper(array $state = []): Episciences_Paper
    {
        $paper = $this->createMock(Episciences_Paper::class);
        $paper->method('isPublished')->willReturn($state['published'] ?? false);
        // The owner is an author; the other authors are co-authors
        $paper->method('isOwnerOrCoAuthor')->willReturn(($state['author'] ?? false) || ($state['owner'] ?? false));
        $paper->method('isOwnerOrCoAuthorOfAnyVersion')->willReturn(($state['author'] ?? false) || ($state['owner'] ?? false));
        $paper->method('isOwner')->willReturn($state['owner'] ?? false);
        $paper->method('isDeleted')->willReturn($state['deleted'] ?? false);
        $paper->method('isRemoved')->willReturn($state['removed'] ?? false);
        $paper->method('getReviewers')->willReturn(($state['reviewer'] ?? false) ? [self::UID => new \stdClass()] : []);
        $paper->method('getReviewer')->willReturn(($state['reviewer'] ?? false) ? new \stdClass() : false);
        $paper->method('isAssignedEditorOrCopyEditor')->willReturn(($state['assigned'] ?? false) || ($state['copyEditor'] ?? false));
        $paper->method('getEditor')->willReturn(($state['assigned'] ?? false) ? new \stdClass() : false);
        $paper->method('getCopyEditor')->willReturn($state['copyEditor'] ?? false);
        $paper->method('getRvid')->willReturn($state['rvid'] ?? RVID);
        $paper->method('getDocid')->willReturn(self::DOCID);
        $paper->method('getPaperid')->willReturn(self::PAPERID);

        return $paper;
    }

    /**
     * @param array<string, mixed> $journalSettings
     * @param int[] $commentTypes
     */
    private function controller(
        Episciences_Paper|false|RuntimeException $paper,
        array $journalSettings = [],
        array $commentTypes = [],
        bool $hasConflict = false
    ): \FileController
    {
        $journal = $this->createMock(Episciences_Review::class);
        $journal->method('getSettings')->willReturn($journalSettings);

        $this->lookups = new ArrayObject();
        self::$hasConflict = $hasConflict;

        // The stubs reach the controller as invoke arguments, the way the front controller passes its own
        $invokeArgs = ['paper' => $paper, 'journal' => $journal, 'commentTypes' => $commentTypes, 'lookups' => $this->lookups];

        return new class (new Zend_Controller_Request_HttpTestCase(), new Zend_Controller_Response_HttpTestCase(), $invokeArgs) extends \FileController {
            private function record(string $lookup): void
            {
                $this->getInvokeArg('lookups')->append($lookup);
            }

            protected function findPaper(int $docId): ?Episciences_Paper
            {
                $this->record('paper');
                $paper = $this->getInvokeArg('paper');
                if ($paper instanceof RuntimeException) {
                    throw $paper;
                }
                return $paper ?: null;
            }

            protected function findJournal(): Episciences_Review
            {
                $this->record('journal');
                return $this->getInvokeArg('journal');
            }

            protected function findCommentTypes(int $docId, string $file): array
            {
                $this->record('comment types');
                return $this->getInvokeArg('commentTypes');
            }

            public static function isConflictDetected(Episciences_Paper $paper, Episciences_Review $journal = null): bool
            {
                return FileControllerDocumentFileAccessTest::$hasConflict;
            }
        };
    }

    /**
     * @return list<string>
     */
    private function lookupsList(): array
    {
        return array_values($this->lookups->getArrayCopy());
    }

    private function isAllowed(\FileController $controller, string $folder, string $file = 'file.pdf'): bool
    {
        $method = new ReflectionMethod($controller, 'isAllowedToReadDocumentFile');
        $method->setAccessible(true);

        return $method->invoke($controller, self::DOCID, $folder, $file);
    }

    public function testUnknownPaperIsRefused(): void
    {
        $this->logInWith();
        $controller = $this->controller(false);

        self::assertFalse($this->isAllowed($controller, 'comments'));
        self::assertSame(['paper'], $this->lookupsList());
    }

    public function testFailureWhileLoadingThePaperIsRefused(): void
    {
        $this->logInWith();

        self::assertFalse($this->isAllowed($this->controller(new RuntimeException('database down')), 'comments'));
    }

    public function testPublishedDataDescriptorIsServedWithoutLookingUpTheRoles(): void
    {
        $controller = $this->controller($this->paper(['published' => true]));

        self::assertTrue($this->isAllowed($controller, 'dd'));
        self::assertSame(['paper'], $this->lookupsList(), 'neither the journal nor the comments must be read');
    }

    public function testAuthorReadsTheFileOfTheirCoverLetter(): void
    {
        $this->logInWith();
        $controller = $this->controller($this->paper(['author' => true]), [], [Episciences_CommentsManager::TYPE_AUTHOR_COMMENT]);

        self::assertTrue($this->isAllowed($controller, 'comments'));
        self::assertContains('comment types', $this->lookupsList());
    }

    public function testAuthorDoesNotReadTheFileOfAnInternalEditorComment(): void
    {
        $this->logInWith();
        $controller = $this->controller($this->paper(['author' => true]), [], [Episciences_CommentsManager::TYPE_EDITOR_COMMENT]);

        self::assertFalse($this->isAllowed($controller, 'comments'));
    }

    public function testReviewerReadsTheFileOfAClarificationRequest(): void
    {
        $this->logInWith([Episciences_Acl::ROLE_REVIEWER]);
        $controller = $this->controller($this->paper(['reviewer' => true]), [], [Episciences_CommentsManager::TYPE_INFO_REQUEST]);

        self::assertTrue($this->isAllowed($controller, 'comments'));
    }

    public function testReviewerDoesNotReadCopyEditingFiles(): void
    {
        $this->logInWith([Episciences_Acl::ROLE_REVIEWER]);
        $controller = $this->controller($this->paper(['reviewer' => true]));

        self::assertFalse($this->isAllowed($controller, 'copy_editing_sources'));
        self::assertNotContains('comment types', $this->lookupsList());
    }

    public function testCommentTypesAreNotLookedUpForAnotherMember(): void
    {
        $this->logInWith();
        $controller = $this->controller($this->paper(), [], [Episciences_CommentsManager::TYPE_INFO_REQUEST]);

        self::assertFalse($this->isAllowed($controller, 'comments'));
        self::assertNotContains('comment types', $this->lookupsList());
    }

    public function testAssignedEditorReadsEveryFile(): void
    {
        $this->logInWith([Episciences_Acl::ROLE_EDITOR]);
        $settings = [Episciences_Review::SETTING_ENCAPSULATE_EDITORS => '1'];

        self::assertTrue($this->isAllowed($this->controller($this->paper(['assigned' => true]), $settings), 'copy_editing_sources'));
    }

    public function testUnassignedEditorOfAJournalNotRestrictingEditorsReadsTheFiles(): void
    {
        $this->logInWith([Episciences_Acl::ROLE_EDITOR]);
        $settings = [Episciences_Review::SETTING_ENCAPSULATE_EDITORS => '0'];

        self::assertTrue($this->isAllowed($this->controller($this->paper(), $settings), 'copy_editing_sources'));
    }

    public function testUnassignedEditorIsRefusedWhenTheJournalRestrictsEditors(): void
    {
        $this->logInWith([Episciences_Acl::ROLE_EDITOR]);
        $settings = [Episciences_Review::SETTING_ENCAPSULATE_EDITORS => '1'];

        self::assertFalse($this->isAllowed($this->controller($this->paper(), $settings), 'copy_editing_sources'));
    }

    public function testUnassignedEditorReadsTheFilesWhenTheJournalNeverSavedOrClearedTheSetting(): void
    {
        $this->logInWith([Episciences_Acl::ROLE_EDITOR]);

        self::assertTrue($this->isAllowed($this->controller($this->paper()), 'copy_editing_sources'));
        self::assertTrue($this->isAllowed(
            $this->controller($this->paper(), [Episciences_Review::SETTING_ENCAPSULATE_EDITORS => '']),
            'copy_editing_sources'
        ));
    }

    public function testEditorInConflictOfInterestIsRefused(): void
    {
        $this->logInWith([Episciences_Acl::ROLE_EDITOR]);
        $controller = $this->controller($this->paper(['assigned' => true]), [], [], true);

        self::assertFalse($this->isAllowed($controller, 'copy_editing_sources'));
    }

    public function testEditorInConflictKeepsWhatTheReviewingPageShowsThem(): void
    {
        $this->logInWith([Episciences_Acl::ROLE_EDITOR, Episciences_Acl::ROLE_REVIEWER]);
        $controller = $this->controller(
            $this->paper(['reviewer' => true]),
            [Episciences_Review::SETTING_ENCAPSULATE_EDITORS => '0'],
            [Episciences_CommentsManager::TYPE_INFO_ANSWER],
            true
        );

        self::assertTrue($this->isAllowed($controller, 'comments'));
    }

    // own submission

    /**
     * As on the administration page (findManagementRefusal()), the author does not handle their own paper: a
     * secretary reads the files of their paper shown to its author, not those of the internal comments
     */
    public function testEditorialStaffOwnerReadsTheFilesShownToTheAuthorOnly(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);

        self::assertFalse($this->isAllowed(
            $this->controller($this->paper(['owner' => true]), [], [Episciences_CommentsManager::TYPE_EDITOR_COMMENT]),
            'comments'
        ));
        self::assertTrue($this->isAllowed(
            $this->controller($this->paper(['owner' => true]), [], [Episciences_CommentsManager::TYPE_AUTHOR_COMMENT]),
            'comments'
        ));
        self::assertTrue($this->isAllowed($this->controller($this->paper(['owner' => true])), 'copy_editing_sources'));
    }

    /** As for the paper management page, a co-author reads the files of an author, whatever their roles */
    public function testEditorialStaffCoAuthorReadsTheFilesOfAnAuthorOnly(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);

        self::assertFalse($this->isAllowed(
            $this->controller($this->paper(['author' => true]), [], [Episciences_CommentsManager::TYPE_EDITOR_COMMENT]),
            'comments'
        ));
        self::assertTrue($this->isAllowed(
            $this->controller($this->paper(['author' => true]), [], [Episciences_CommentsManager::TYPE_AUTHOR_COMMENT]),
            'comments'
        ));
    }

    // deleted or removed paper

    /**
     * @return array<string, array{array<string, bool>, string[], string, int[]}> paper state, roles, folder, comment types
     */
    public static function closedToNonStaffProvider(): array
    {
        $cases = [];

        foreach (['deleted', 'removed'] as $status) {
            $cases += [
                "owner, $status" => [['owner' => true, $status => true], [Episciences_Acl::ROLE_MEMBER], 'comments', [Episciences_CommentsManager::TYPE_AUTHOR_COMMENT]],
                "co-author, $status" => [['author' => true, $status => true], [Episciences_Acl::ROLE_MEMBER], 'copy_editing_sources', []],
                "reviewer, $status" => [['reviewer' => true, $status => true], [Episciences_Acl::ROLE_REVIEWER], 'comments', [Episciences_CommentsManager::TYPE_AUTHOR_COMMENT]],
                "editorial staff owner, $status" => [['owner' => true, $status => true], [Episciences_Acl::ROLE_SECRETARY], 'comments', [Episciences_CommentsManager::TYPE_AUTHOR_COMMENT]],
            ];
        }

        return $cases;
    }

    /**
     * As its pages, a paper deleted by its author or removed by the journal is closed to its author, co-authors
     * and reviewers
     *
     * @param array<string, bool> $state
     * @param string[] $roles
     * @param int[] $commentTypes
     */
    #[DataProvider('closedToNonStaffProvider')]
    public function testDeletedOrRemovedPaperIsClosedToItsAuthorsAndReviewers(array $state, array $roles, string $folder, array $commentTypes): void
    {
        $this->logInAs($roles);

        self::assertFalse($this->isAllowed($this->controller($this->paper($state), [], $commentTypes), $folder));
    }

    public function testDeletedOrRemovedPaperStaysReadableByItsEditorialStaff(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);

        self::assertTrue($this->isAllowed($this->controller($this->paper(['deleted' => true])), 'copy_editing_sources'));
        self::assertTrue($this->isAllowed($this->controller($this->paper(['removed' => true])), 'comments'));
    }

    // security log

    public function testRefusedFileIsLoggedAsAMaskedNotFound(): void
    {
        $this->logInWith([Episciences_Acl::ROLE_REVIEWER]);

        $this->isAllowed($this->controller($this->paper(['reviewer' => true])), 'copy_editing_sources', 'sources.zip');

        $records = $this->securityLogRecords();
        self::assertCount(1, $records);
        self::assertSame(AccessLog::NOT_FOUND_MASKED, $records[0]->message);
        self::assertSame('document_file_access', $records[0]->context['reason']);
        self::assertSame(self::DOCID, $records[0]->context['docid']);
        self::assertSame('copy_editing_sources', $records[0]->context['folder']);
        self::assertSame('sources.zip', $records[0]->context['file']);
    }

    public function testServedFileIsNotLogged(): void
    {
        $this->logInWith();

        $this->isAllowed($this->controller($this->paper(['author' => true]), [], [Episciences_CommentsManager::TYPE_AUTHOR_COMMENT]), 'comments');

        self::assertSame([], $this->securityLogRecords());
    }

    /**
     * Nothing was refused: the paper does not exist, or could not be read
     */
    public function testUnknownOrUnreadablePaperIsNotLogged(): void
    {
        $this->logInWith();

        $this->isAllowed($this->controller(false), 'comments');
        $this->isAllowed($this->controller(new RuntimeException('database down')), 'comments');

        self::assertSame([], $this->securityLogRecords());
    }

    /**
     * renderNotFound() logs only the 404 answers hiding a refusal, not the missing files
     */
    public function testOnlyTheNotFoundHidingARefusalIsLogged(): void
    {
        $controller = new class (new Zend_Controller_Request_HttpTestCase(), new Zend_Controller_Response_HttpTestCase()) extends \FileController {
            public function renderScript($script, $name = null): void
            {
            }
        };
        $controller->view = new \Zend_View();
        $renderNotFound = new ReflectionMethod(\FileController::class, 'renderNotFound');

        $renderNotFound->invoke($controller);
        self::assertSame([], $this->securityLogRecords());

        $renderNotFound->invoke($controller, 'rating_report_access');
        self::assertSame([[AccessLog::NOT_FOUND_MASKED, 'rating_report_access']], $this->loggedEvents());
        self::assertSame(404, $controller->getResponse()->getHttpResponseCode());
    }

    // upload and removal of the files attached to a message about a paper

    /**
     * Controller whose paper, journal, conflict of interest answer and upload token are stubbed
     *
     * @return class-string<\FileController>
     */
    private static function documentFileController(): string
    {
        $controller = new class (new Zend_Controller_Request_HttpTestCase(), new Zend_Controller_Response_HttpTestCase()) extends \FileController {
            protected function findPaper(int $docId): ?Episciences_Paper
            {
                FileControllerDocumentFileAccessTest::$paperLookups[] = 'version ' . $docId;
                return self::storedPaper();
            }

            protected function findLatestVersion(int $paperId): ?Episciences_Paper
            {
                FileControllerDocumentFileAccessTest::$paperLookups[] = 'latest version ' . $paperId;
                if (FileControllerDocumentFileAccessTest::$latestVersionFromDatabase) {
                    return parent::findLatestVersion($paperId);
                }
                return self::storedPaper();
            }

            /**
             * The versions are looked up in the current journal only
             *
             * @return list<Episciences_Paper>
             */
            protected function findPaperVersions(int $paperId): array
            {
                $paper = self::storedPaper();

                return $paper !== null && $paper->getRvid() === RVID ? [$paper] : [];
            }

            private static function storedPaper(): ?Episciences_Paper
            {
                $paper = FileControllerDocumentFileAccessTest::$storedPaper;
                if ($paper instanceof RuntimeException) {
                    throw $paper;
                }
                return $paper ?: null;
            }

            protected function findJournal(): Episciences_Review
            {
                return FileControllerDocumentFileAccessTest::$storedJournal ?? throw new RuntimeException('No journal');
            }

            public static function isConflictDetected(Episciences_Paper $paper, ?Episciences_Review $journal = null): bool
            {
                return FileControllerDocumentFileAccessTest::$hasConflict;
            }

            protected function uploadedFileToken(): UploadedFileToken
            {
                // Configured, so that the upload goes on to the access check; no file is ever removed, as no
                // request below sends a valid token
                return new UploadedFileToken(4242, str_repeat('t', UploadedFileToken::MIN_SECRET_LENGTH));
            }
        };

        return $controller::class;
    }

    /**
     * @param array<string, mixed> $journalSettings
     */
    private function givenPaper(Episciences_Paper|false|RuntimeException $paper, array $journalSettings = [], bool $hasConflict = false): void
    {
        $journal = $this->createMock(Episciences_Review::class);
        $journal->method('getSettings')->willReturn($journalSettings);

        self::$storedPaper = $paper;
        self::$storedJournal = $journal;
        self::$hasConflict = $hasConflict;
    }

    /**
     * Removal of a file attached to a message about the paper. The access granted, the removal goes on to the
     * upload token of the file, which no request sends: it is refused there, and the file is never removed.
     *
     * @param array<string, mixed>|null $ids ids posted, the paper id by default
     */
    private function removeAttachment(?array $ids = null): int
    {
        $ids ??= ['paperId' => (string)self::PAPERID];
        $request = $this->xhrPostRequest(['path' => '', 'file' => 'note.pdf'] + $ids, true);

        return $this->dispatch(self::documentFileController(), 'delete', $request)->statusCode();
    }

    private function isAccessGranted(): bool
    {
        return in_array([AccessLog::TOKEN_INVALID, 'uploaded_file_token'], $this->loggedEvents(), true);
    }

    private function assertWriteRefused(int $statusCode): void
    {
        self::assertSame(403, $statusCode);
        self::assertSame([[AccessLog::HTTP_FORBIDDEN, 'document_file_write']], $this->loggedEvents());
    }

    public function testAuthorOrCoAuthorHandlesTheAttachments(): void
    {
        $this->logInWith();
        $this->givenPaper($this->paper(['author' => true]));

        $this->removeAttachment();

        self::assertTrue($this->isAccessGranted());
        self::assertSame(['latest version ' . self::PAPERID], self::$paperLookups);
    }

    public function testAssignedEditorHandlesTheAttachments(): void
    {
        $this->logInWith([Episciences_Acl::ROLE_EDITOR]);
        $this->givenPaper($this->paper(['assigned' => true]), [Episciences_Review::SETTING_ENCAPSULATE_EDITORS => '1']);

        $this->removeAttachment();

        self::assertTrue($this->isAccessGranted());
    }

    public function testAssignedGuestEditorHandlesTheAttachments(): void
    {
        $this->logInWith([Episciences_Acl::ROLE_GUEST_EDITOR]);
        $this->givenPaper($this->paper(['assigned' => true]));

        $this->removeAttachment();

        self::assertTrue($this->isAccessGranted());
    }

    public function testAssignedCopyEditorHandlesTheAttachments(): void
    {
        $this->logInWith([Episciences_Acl::ROLE_COPY_EDITOR]);
        $this->givenPaper($this->paper(['copyEditor' => true]), [Episciences_Review::SETTING_ENCAPSULATE_COPY_EDITORS => '1']);

        $this->removeAttachment();

        self::assertTrue($this->isAccessGranted());
    }

    public function testSecretaryHandlesTheAttachmentsOfEveryPaper(): void
    {
        $this->logInWith([Episciences_Acl::ROLE_SECRETARY]);
        $this->givenPaper($this->paper(), [Episciences_Review::SETTING_ENCAPSULATE_EDITORS => '1']);

        $this->removeAttachment();

        self::assertTrue($this->isAccessGranted());
    }

    public function testUnassignedEditorHandlesTheAttachmentsWhenTheJournalDoesNotRestrictEditors(): void
    {
        $this->logInWith([Episciences_Acl::ROLE_EDITOR]);
        $this->givenPaper($this->paper(), [Episciences_Review::SETTING_ENCAPSULATE_EDITORS => '0']);

        $this->removeAttachment();

        self::assertTrue($this->isAccessGranted());
    }

    public function testUnassignedEditorDoesNotHandleTheAttachmentsWhenTheJournalRestrictsEditors(): void
    {
        $this->logInWith([Episciences_Acl::ROLE_EDITOR]);
        $this->givenPaper($this->paper(), [Episciences_Review::SETTING_ENCAPSULATE_EDITORS => '1']);

        $this->assertWriteRefused($this->removeAttachment());
    }

    public function testUnassignedGuestEditorDoesNotHandleTheAttachments(): void
    {
        $this->logInWith([Episciences_Acl::ROLE_GUEST_EDITOR]);
        $this->givenPaper($this->paper(), [Episciences_Review::SETTING_ENCAPSULATE_EDITORS => '0']);

        $this->assertWriteRefused($this->removeAttachment());
    }

    public function testEditorInConflictOfInterestDoesNotHandleTheAttachments(): void
    {
        $this->logInWith([Episciences_Acl::ROLE_EDITOR]);
        $this->givenPaper($this->paper(['assigned' => true]), [], true);

        $this->assertWriteRefused($this->removeAttachment());
    }

    public function testReviewerDoesNotHandleTheAttachments(): void
    {
        $this->logInWith([Episciences_Acl::ROLE_REVIEWER]);
        $this->givenPaper($this->paper(['reviewer' => true]));

        $this->assertWriteRefused($this->removeAttachment());
    }

    public function testAuthorInConflictOfInterestKeepsHandlingTheAttachments(): void
    {
        // The conflict of interest only concerns the editorial role
        $this->logInWith();
        $this->givenPaper($this->paper(['author' => true]), [], true);

        $this->removeAttachment();

        self::assertTrue($this->isAccessGranted());
    }

    /**
     * @return array<string, array{bool}>
     */
    public static function paperOutOfJournalProvider(): array
    {
        return ['unknown paper' => [false], 'paper of another journal' => [true]];
    }

    #[DataProvider('paperOutOfJournalProvider')]
    public function testPaperOutOfTheJournalIsAnsweredAsUnknown(bool $isOfAnotherJournal): void
    {
        $this->logInWith();
        $this->givenPaper($isOfAnotherJournal ? $this->paper(['author' => true, 'rvid' => RVID + 1]) : false);

        self::assertSame(404, $this->removeAttachment());
        self::assertSame(
            [[AccessLog::NOT_FOUND_MASKED, 'paper_not_in_journal', self::PAPERID]],
            $this->loggedEvents('reason', 'paperid')
        );
    }

    public function testVersionOfAnotherJournalIsAnsweredAsUnknown(): void
    {
        $this->logInWith();
        $this->givenPaper($this->paper(['author' => true, 'rvid' => RVID + 1]));

        self::assertSame(404, $this->removeAttachment(['docId' => (string)self::DOCID]));
        self::assertSame([[AccessLog::NOT_FOUND_MASKED, 'paper_not_in_journal']], $this->loggedEvents());
    }

    public function testUnknownVersionIsAnsweredAsUnknown(): void
    {
        // The versions are looked up in the current journal only: a version of another journal is not found either
        $this->logInWith();
        $this->givenPaper(false);

        self::assertSame(404, $this->removeAttachment(['docId' => (string)self::DOCID]));
        self::assertSame(['version ' . self::DOCID], self::$paperLookups);
    }

    public function testUploadForAPaperOutOfTheJournalIsAnsweredAsUnknown(): void
    {
        $this->logInWith();
        $this->givenPaper($this->paper(['author' => true, 'rvid' => RVID + 1]));
        $request = $this->xhrPostRequest(['path' => '', 'paperId' => (string)self::PAPERID], true);

        $result = $this->dispatch(self::documentFileController(), 'upload', $request);

        self::assertSame(404, $result->statusCode());
        self::assertSame(['status' => 'error'], $result->json());
        self::assertSame([[AccessLog::NOT_FOUND_MASKED, 'paper_not_in_journal']], $this->loggedEvents());
    }

    public function testUploadOfATemporaryVersionFileOfAnotherJournalIsAnsweredAsUnknown(): void
    {
        $this->logInWith();
        $this->givenPaper($this->paper(['author' => true, 'rvid' => RVID + 1]));
        $request = $this->xhrPostRequest(['path' => 'tmp_attachments', 'docId' => (string)self::DOCID], true);

        $result = $this->dispatch(self::documentFileController(), 'upload', $request);

        self::assertSame(404, $result->statusCode());
        self::assertSame(['status' => 'error'], $result->json());
    }

    /**
     * Earlier version of the paper, whose editors and copy editors were unassigned when a new version was
     * submitted: the assignment is looked up on the latest version (see Episciences_Paper::isAssignedEditorOrCopyEditor())
     */
    private function earlierVersion(bool $isAssignedToTheLatestVersion): Episciences_Paper
    {
        $latest = $this->createMock(Episciences_Paper::class);
        $latest->method('getEditor')->willReturn($isAssignedToTheLatestVersion ? new \stdClass() : false);
        $latest->method('getCopyEditor')->willReturn(false);

        $version = $this->createPartialMock(Episciences_Paper::class, [
            'getRvid', 'getDocid', 'getPaperid', 'isOwnerOrCoAuthor', 'getEditor', 'getCopyEditor', 'findLatestVersionForAssignmentCheck',
        ]);
        $version->method('getRvid')->willReturn(RVID);
        $version->method('getDocid')->willReturn(self::DOCID);
        $version->method('getPaperid')->willReturn(self::PAPERID);
        $version->method('isOwnerOrCoAuthor')->willReturn(false);
        $version->method('getEditor')->willReturn(false);
        $version->method('getCopyEditor')->willReturn(false);
        $version->method('findLatestVersionForAssignmentCheck')->willReturn($latest);

        return $version;
    }

    public function testEditorAssignedToTheLatestVersionHandlesTheAttachmentsOfAnEarlierVersion(): void
    {
        $this->logInWith([Episciences_Acl::ROLE_EDITOR]);
        $this->givenPaper($this->earlierVersion(true), [Episciences_Review::SETTING_ENCAPSULATE_EDITORS => '1']);

        $this->removeAttachment(['docId' => (string)self::DOCID]);

        self::assertTrue($this->isAccessGranted());
    }

    public function testEditorAssignedToNoVersionDoesNotHandleTheAttachmentsOfAnEarlierVersion(): void
    {
        $this->logInWith([Episciences_Acl::ROLE_EDITOR]);
        $this->givenPaper($this->earlierVersion(false), [Episciences_Review::SETTING_ENCAPSULATE_EDITORS => '1']);

        $this->assertWriteRefused($this->removeAttachment(['docId' => (string)self::DOCID]));
    }

    public function testLatestVersionIsLookedUpInTheJournal(): void
    {
        $this->logInWith();
        $this->givenPaper(false);
        self::$latestVersionFromDatabase = true;

        self::assertSame(404, $this->removeAttachment());

        $paperQueries = array_values(array_filter(
            $this->db->selects(),
            static fn(string $sql): bool => str_contains($sql, 'FROM `PAPERS`')
        ));
        self::assertCount(1, $paperQueries);
        self::assertMatchesRegularExpression('/\(RVID = \'?' . RVID . '\'?\)/', $paperQueries[0]);
        self::assertSame([[AccessLog::NOT_FOUND_MASKED, 'paper_not_in_journal']], $this->loggedEvents());
    }

    public function testFailureWhileLoadingThePaperRefusesTheAttachments(): void
    {
        $this->logInWith();
        $this->givenPaper(new RuntimeException('Database unavailable'));

        self::assertSame(403, $this->removeAttachment());
        self::assertFalse($this->isAccessGranted());
    }

    public function testAttachmentsWithoutPaperStayInTheSessionDirectory(): void
    {
        $this->logInWith([Episciences_Acl::ROLE_REVIEWER]);

        $this->removeAttachment(['docId' => '0', 'paperId' => '', 'pcId' => '0']);

        self::assertTrue($this->isAccessGranted());
        self::assertSame([], self::$paperLookups);
    }

    public function testUploadOfAnAttachmentIsRefusedToAReviewer(): void
    {
        $this->logInWith([Episciences_Acl::ROLE_REVIEWER]);
        $this->givenPaper($this->paper(['reviewer' => true]));
        $request = $this->xhrPostRequest(['path' => '', 'paperId' => (string)self::PAPERID], true);

        $result = $this->dispatch(self::documentFileController(), 'upload', $request);

        $this->assertWriteRefused($result->statusCode());
        self::assertSame(['status' => 'error'], $result->json());
    }

    /**
     * @return array<string, array{string, mixed}>
     */
    public static function invalidIdProvider(): array
    {
        return [
            'docId list' => ['docId', ['12']],
            'paperId not a number' => ['paperId', 'abc'],
            'paperId negative' => ['paperId', '-33'],
            'pcId with exponent' => ['pcId', '1e3'],
        ];
    }

    #[DataProvider('invalidIdProvider')]
    public function testRemovalWithAnInvalidIdIsRejected(string $name, mixed $value): void
    {
        $this->logInWith();
        $this->givenPaper($this->paper(['author' => true]));

        self::assertSame(400, $this->removeAttachment([$name => $value]));
        self::assertSame([], self::$paperLookups);
    }

    #[DataProvider('invalidIdProvider')]
    public function testUploadWithAnInvalidIdIsRejected(string $name, mixed $value): void
    {
        $this->logInWith();
        $this->givenPaper($this->paper(['author' => true]));
        $request = $this->xhrPostRequest(['path' => '', $name => $value], true);

        $result = $this->dispatch(self::documentFileController(), 'upload', $request);

        self::assertSame(400, $result->statusCode());
        self::assertSame([], self::$paperLookups);
    }
}
