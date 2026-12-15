<?php

declare(strict_types=1);

namespace unit\modules\journal\controllers;

use Episciences\Reviewer\InvitationToken;
use Episciences\Security\AccessLog;
use Episciences_CommentsManager;
use Episciences_Paper;
use Episciences_User_Assignment;
use Episciences_User_Invitation;
use Episciences_User_Tmp;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use RuntimeException;
use unit\library\Episciences\Security\SecurityLogCaptureTrait;
use unit\modules\ControllerTestCase;
use unit\modules\support\DispatchResult;
use Zend_Controller_Request_HttpTestCase;
use Zend_Controller_Response_HttpTestCase;
use Zend_Registry;

require_once dirname(__DIR__, 3) . '/library/Episciences/Security/SecurityLogCaptureTrait.php';

/**
 * Cover letter file of the reviewer invitation page (ReviewerController::invitationfileAction()): the invitee has
 * not answered yet, so the invitation link, not the reviewer rights, gives access to it - including to a reviewer
 * without an account. Any refusal answers 404.
 *
 * The action runs for real; the lookups of the invitation, the temporary reviewer, the paper and the comment are
 * stubbed, the documents live in a real directory, and the final file delivery (openFile) is replaced by a recorder.
 */
final class ReviewerControllerInvitationFileTest extends ControllerTestCase
{
    use SecurityLogCaptureTrait;

    public const SECRET = 'invitation-file-test-secret';
    private const ROW_SECRET = '0f1e2d3c4b5a69788796a5b4c3d2e1f00f1e2d3c4b5a69788796a5b4c3d2e1f0';
    private const INVITATION_ID = 7;
    private const INVITED_UID = 200;
    private const OTHER_UID = 100;
    private const DOCID = 19693;
    private const PCID = 37525;
    private const FILE = 'Response_and_highlighted_changes_.pdf';
    private const TMP_EMAIL = 'invited@example.org';

    /** @var class-string<\ReviewerController> */
    private string $controllerClass = \ReviewerController::class;

    private string $documentsDir = '';

    protected function setUp(): void
    {
        self::loadController('journal', 'ReviewerController');

        $this->documentsDir = sys_get_temp_dir() . '/invitation-file-test-' . bin2hex(random_bytes(4)) . '/';
        mkdir($this->documentsDir . self::DOCID . '/comments', 0777, true);
        file_put_contents($this->documentsDir . self::DOCID . '/comments/' . self::FILE, '%PDF-1.4');

        $this->controllerClass = get_class(new class (new Zend_Controller_Request_HttpTestCase(), new Zend_Controller_Response_HttpTestCase()) extends \ReviewerController {
            /** @var array{Episciences_User_Invitation, Episciences_User_Assignment}|null */
            public static ?array $found = null;
            public static ?Episciences_User_Tmp $tmpUser = null;
            public static ?Episciences_Paper $paper = null;
            /** @var array<string, mixed>|null */
            public static ?array $comment = null;
            public static string $documentsDir = '';
            public static ?RuntimeException $failure = null;
            /** @var list<array{string, bool}> */
            public static array $served = [];

            protected function getInvitationToken(): InvitationToken
            {
                return new InvitationToken(ReviewerControllerInvitationFileTest::SECRET);
            }

            protected function findInvitationOfJournal(mixed $invitationId): ?array
            {
                if (self::$failure !== null) {
                    throw self::$failure;
                }

                return self::$found !== null && (string)$invitationId === (string)self::$found[0]->getId() ? self::$found : null;
            }

            protected function findTmpUser(int $uid): ?Episciences_User_Tmp
            {
                return self::$tmpUser;
            }

            protected function findInvitedPaper(int $docId): ?Episciences_Paper
            {
                return self::$paper;
            }

            protected function findComment(int $pcid): ?array
            {
                return self::$comment !== null && (int)self::$comment['PCID'] === $pcid ? self::$comment : null;
            }

            protected function documentPath(int $docId): string
            {
                return self::$documentsDir . $docId;
            }

            protected function openFile(string $file, bool $forceDownload = false): void
            {
                self::$served[] = [$file, $forceDownload];
            }
        });

        $class = $this->controllerClass;
        $class::$found = null;
        $class::$tmpUser = null;
        $class::$paper = $this->paper();
        $class::$comment = self::comment();
        $class::$documentsDir = $this->documentsDir;
        $class::$failure = null;
        $class::$served = [];
    }

    protected function tearDown(): void
    {
        foreach (glob($this->documentsDir . self::DOCID . '/comments/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->documentsDir . self::DOCID . '/comments');
        rmdir($this->documentsDir . self::DOCID);
        rmdir($this->documentsDir);
    }

    private static function linkToken(): string
    {
        return (new InvitationToken(self::SECRET))->compute(self::INVITATION_ID, self::ROW_SECRET);
    }

    /**
     * @return array<string, mixed>
     */
    private static function comment(int $type = Episciences_CommentsManager::TYPE_AUTHOR_COMMENT, int $docId = self::DOCID, ?string $file = self::FILE): array
    {
        return ['PCID' => (string)self::PCID, 'DOCID' => (string)$docId, 'TYPE' => (string)$type, 'FILE' => $file];
    }

    /**
     * @return MockObject&Episciences_Paper
     */
    private function paper(bool $accepted = false)
    {
        $paper = $this->createMock(Episciences_Paper::class);
        $paper->method('isAccepted')->willReturn($accepted);

        return $paper;
    }

    /**
     * @return MockObject&Episciences_User_Invitation
     */
    private function invitation(?string $rowSecret = self::ROW_SECRET, bool $expired = false, bool $answered = false)
    {
        $invitation = $this->createMock(Episciences_User_Invitation::class);
        $invitation->method('getId')->willReturn(self::INVITATION_ID);
        $invitation->method('getToken')->willReturn($rowSecret);
        $invitation->method('isPendingRow')->willReturn(true);
        $invitation->method('hasExpired')->willReturn($expired);
        $invitation->method('isAnswered')->willReturn($answered);

        return $invitation;
    }

    /**
     * @return MockObject&Episciences_User_Assignment
     */
    private function assignment(bool $tmpUser = false)
    {
        $assignment = $this->createMock(Episciences_User_Assignment::class);
        $assignment->method('getUid')->willReturn(self::INVITED_UID);
        $assignment->method('getItemid')->willReturn(self::DOCID);
        $assignment->method('isTmp_user')->willReturn($tmpUser);

        return $assignment;
    }

    private function tmpUser(): Episciences_User_Tmp
    {
        $tmpUser = new Episciences_User_Tmp();
        $tmpUser->setEmail(self::TMP_EMAIL);

        return $tmpUser;
    }

    /**
     * Requests the cover letter file of the invitation
     *
     * @param array<string, string> $params link parameters (token, tmp), besides the invitation and comment ids
     */
    private function requestFile(
        Episciences_User_Invitation $invitation,
        Episciences_User_Assignment $assignment,
        array                       $params = [],
        ?Episciences_User_Tmp       $tmpUser = null
    ): DispatchResult
    {
        $class = $this->controllerClass;
        $class::$found = [$invitation, $assignment];
        $class::$tmpUser = $tmpUser;
        $class::$served = [];

        return $this->dispatch(
            $this->controllerClass,
            'invitationfile',
            $this->getRequest([], $params + ['id' => (string)self::INVITATION_ID, 'pcid' => (string)self::PCID])
        );
    }

    private function assertServed(DispatchResult $result): void
    {
        $class = $this->controllerClass;

        self::assertSame(200, $result->statusCode());
        self::assertSame([[realpath($this->documentsDir . self::DOCID . '/comments/' . self::FILE), false]], $class::$served);
    }

    private function assertRefused(DispatchResult $result): void
    {
        $class = $this->controllerClass;

        self::assertSame(404, $result->statusCode());
        self::assertSame([], $class::$served);
    }

    // -------------------------------------------------------------------------
    // who holds the invitation
    // -------------------------------------------------------------------------

    public function testLoggedInviteeWhoHasNotAnsweredGetsTheCoverLetter(): void
    {
        $this->logInAs([], self::INVITED_UID);

        $this->assertServed($this->requestFile($this->invitation(), $this->assignment()));
    }

    public function testVisitorWithTheInvitationLinkGetsTheCoverLetter(): void
    {
        $this->assertServed($this->requestFile($this->invitation(), $this->assignment(), ['token' => self::linkToken()]));
    }

    public function testReviewerWithoutAccountWithTheInvitationLinkGetsTheCoverLetter(): void
    {
        $result = $this->requestFile(
            $this->invitation(),
            $this->assignment(tmpUser: true),
            ['token' => self::linkToken()],
            $this->tmpUser()
        );

        $this->assertServed($result);
    }

    public function testReviewerWithoutAccountUnknownIsRefused(): void
    {
        $this->assertRefused($this->requestFile($this->invitation(), $this->assignment(tmpUser: true), ['token' => self::linkToken()]));
    }

    public function testVisitorWithoutTheLinkTokenIsRefused(): void
    {
        $this->assertRefused($this->requestFile($this->invitation(), $this->assignment()));
    }

    public function testOtherAccountWithoutTheLinkTokenIsRefused(): void
    {
        $this->logInAs([], self::OTHER_UID);

        $this->assertRefused($this->requestFile($this->invitation(), $this->assignment()));
    }

    public function testLegacyInvitationWithoutAccountKeepsTheEmailCheck(): void
    {
        $invitation = $this->invitation(rowSecret: null);
        $assignment = $this->assignment(tmpUser: true);

        $this->assertServed($this->requestFile($invitation, $assignment, ['tmp' => md5(self::TMP_EMAIL)], $this->tmpUser()));
        $this->assertRefused($this->requestFile($invitation, $assignment, ['tmp' => md5('other@example.org')], $this->tmpUser()));
    }

    /**
     * The page of such an invitation is shown to anyone holding its id: its files are kept for the invitee
     */
    public function testLegacyInvitationWithAccountRequiresTheInviteeLoggedIn(): void
    {
        $invitation = $this->invitation(rowSecret: null);

        $this->assertRefused($this->requestFile($invitation, $this->assignment()));

        $this->logInAs([], self::OTHER_UID);
        $this->assertRefused($this->requestFile($invitation, $this->assignment()));

        $this->logInAs([], self::INVITED_UID);
        $this->assertServed($this->requestFile($invitation, $this->assignment()));
    }

    public function testUnknownInvitationIsRefused(): void
    {
        $class = $this->controllerClass;
        $class::$found = null;

        $result = $this->dispatch(
            $this->controllerClass,
            'invitationfile',
            $this->getRequest([], ['id' => (string)self::INVITATION_ID, 'pcid' => (string)self::PCID, 'token' => self::linkToken()])
        );

        $this->assertRefused($result);
    }

    // -------------------------------------------------------------------------
    // invitation and paper no longer open
    // -------------------------------------------------------------------------

    public function testExpiredInvitationIsRefused(): void
    {
        $this->assertRefused($this->requestFile($this->invitation(expired: true), $this->assignment(), ['token' => self::linkToken()]));
    }

    public function testAnsweredInvitationIsRefused(): void
    {
        $this->assertRefused($this->requestFile($this->invitation(answered: true), $this->assignment(), ['token' => self::linkToken()]));
    }

    public function testPaperNoLongerToBeReviewedIsRefused(): void
    {
        $class = $this->controllerClass;
        $class::$paper = $this->paper(accepted: true);

        $this->assertRefused($this->requestFile($this->invitation(), $this->assignment(), ['token' => self::linkToken()]));
    }

    // -------------------------------------------------------------------------
    // the requested comment and its file
    // -------------------------------------------------------------------------

    /**
     * @return array<string, array{array<string, mixed>|null, array<string, string>}>
     */
    public static function refusedCommentProvider(): array
    {
        return [
            'exchange with the reviewers' => [self::comment(Episciences_CommentsManager::TYPE_INFO_ANSWER), []],
            'internal editorial comment' => [self::comment(Episciences_CommentsManager::TYPE_EDITOR_COMMENT), []],
            'comment of another paper' => [self::comment(docId: self::DOCID + 1), []],
            'comment without file' => [self::comment(file: null), []],
            'file name with a path' => [self::comment(file: '../reports/report.pdf'), []],
            'unknown comment' => [null, []],
            'comment id not numeric' => [self::comment(), ['pcid' => '37525 OR 1=1']],
        ];
    }

    /**
     * @param array<string, mixed>|null $comment
     * @param array<string, string> $params
     */
    #[DataProvider('refusedCommentProvider')]
    public function testOnlyTheCoverLetterOfTheInvitedVersionIsServed(?array $comment, array $params): void
    {
        $class = $this->controllerClass;
        $class::$comment = $comment;

        $this->assertRefused($this->requestFile($this->invitation(), $this->assignment(), $params + ['token' => self::linkToken()]));
        self::assertSame([[AccessLog::NOT_FOUND_MASKED, 'invitation_file']], $this->loggedEvents());
    }

    public function testCoverLetterMissingOnDiskIsRefused(): void
    {
        unlink($this->documentsDir . self::DOCID . '/comments/' . self::FILE);

        $this->assertRefused($this->requestFile($this->invitation(), $this->assignment(), ['token' => self::linkToken()]));
    }

    public function testFailedLookupIsRefusedAndLogged(): void
    {
        $logHandler = new TestHandler();
        Zend_Registry::set('appLogger', new Logger('test', [$logHandler]));
        $class = $this->controllerClass;
        $class::$failure = new RuntimeException('database unavailable');

        $result = $this->dispatch(
            $this->controllerClass,
            'invitationfile',
            $this->getRequest([], ['id' => (string)self::INVITATION_ID, 'pcid' => (string)self::PCID, 'token' => self::linkToken()])
        );

        $this->assertRefused($result);
        self::assertTrue($logHandler->hasWarningThatContains('Invitation file access check failed'));
    }
}
