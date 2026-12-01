<?php

declare(strict_types=1);

namespace unit\modules\journal\controllers;

use Episciences\Reviewer\InvitationToken;
use Episciences\Security\AccessLog;
use Episciences_CommentsManager;
use Episciences_Paper;
use Episciences_User;
use Episciences_User_Assignment;
use Episciences_User_Invitation;
use Episciences_User_Tmp;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use Zend_Auth;
use Zend_Auth_Storage_NonPersistent;
use Zend_Controller_Request_HttpTestCase;
use Zend_Controller_Response_HttpTestCase;
use Zend_View;
use unit\library\Episciences\Security\SecurityLogCaptureTrait;

require_once dirname(__DIR__, 3) . '/library/Episciences/Security/SecurityLogCaptureTrait.php';

/**
 * Cover letter file of the reviewer invitation page: the invitee has not answered yet, so the invitation link,
 * not the reviewer rights, gives access to it - including to a reviewer without an account.
 * findInvitationCoverLetter() is run for real with mocked invitation, assignment, paper and comment.
 */
final class ReviewerControllerInvitationFileTest extends TestCase
{
    use SecurityLogCaptureTrait;

    private const SECRET = 'invitation-file-test-secret';
    private const ROW_SECRET = '0f1e2d3c4b5a69788796a5b4c3d2e1f00f1e2d3c4b5a69788796a5b4c3d2e1f0';
    private const INVITATION_ID = 7;
    private const INVITED_UID = 200;
    private const OTHER_UID = 100;
    private const DOCID = 19693;
    private const PCID = 37525;
    private const FILE = 'Response_and_highlighted_changes_.pdf';
    private const TMP_EMAIL = 'invited@example.org';

    private mixed $previousAuthStorage = null;
    /** @var \ReviewerController&object{paper: Episciences_Paper|null, comment: array<string, mixed>|null} */
    private ?\ReviewerController $controller = null;

    protected function setUp(): void
    {
        require_once APPLICATION_PATH . '/modules/journal/controllers/ReviewerController.php';

        $this->previousAuthStorage = Zend_Auth::getInstance()->getStorage();
        Zend_Auth::getInstance()->setStorage(new Zend_Auth_Storage_NonPersistent());

        $this->controller = new class (
            new Zend_Controller_Request_HttpTestCase(),
            new Zend_Controller_Response_HttpTestCase()
        ) extends \ReviewerController {
            public ?Episciences_Paper $paper = null;

            /** @var array<string, mixed>|null */
            public ?array $comment = null;

            protected function getInvitationToken(): InvitationToken
            {
                return new InvitationToken('invitation-file-test-secret');
            }

            protected function findInvitedPaper(int $docId): ?Episciences_Paper
            {
                return $this->paper;
            }

            protected function findComment(int $pcid): ?array
            {
                return $this->comment !== null && (int)$this->comment['PCID'] === $pcid ? $this->comment : null;
            }
        };
        $this->controller->view = new Zend_View();
        $this->controller->paper = $this->paper();
        $this->controller->comment = self::comment();
    }

    protected function tearDown(): void
    {
        Zend_Auth::getInstance()->setStorage($this->previousAuthStorage);
    }

    private function logIn(int $uid): void
    {
        Zend_Auth::getInstance()->getStorage()->write(new Episciences_User(['UID' => $uid, 'EMAIL' => 'logged@example.org']));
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
     * @param array<string, string> $params
     * @return array{docId: int, name: string}|null
     */
    private function coverLetter(
        Episciences_User_Invitation $invitation,
        Episciences_User_Assignment $assignment,
        array                       $params,
        ?Episciences_User_Tmp       $tmpUser = null
    ): ?array
    {
        $request = new Zend_Controller_Request_HttpTestCase();
        $request->setParams($params + ['pcid' => (string)self::PCID]);

        $method = new ReflectionMethod(\ReviewerController::class, 'findInvitationCoverLetter');
        $method->setAccessible(true);

        return $method->invoke($this->controller, $request, $invitation, $assignment, $tmpUser);
    }

    private const EXPECTED = ['docId' => self::DOCID, 'name' => self::FILE];

    // -------------------------------------------------------------------------
    // who holds the invitation
    // -------------------------------------------------------------------------

    public function testLoggedInviteeWhoHasNotAnsweredGetsTheCoverLetter(): void
    {
        $this->logIn(self::INVITED_UID);

        self::assertSame(self::EXPECTED, $this->coverLetter($this->invitation(), $this->assignment(), []));
    }

    public function testVisitorWithTheInvitationLinkGetsTheCoverLetter(): void
    {
        self::assertSame(self::EXPECTED, $this->coverLetter($this->invitation(), $this->assignment(), ['token' => self::linkToken()]));
    }

    public function testReviewerWithoutAccountWithTheInvitationLinkGetsTheCoverLetter(): void
    {
        $result = $this->coverLetter(
            $this->invitation(),
            $this->assignment(tmpUser: true),
            ['token' => self::linkToken()],
            $this->tmpUser()
        );

        self::assertSame(self::EXPECTED, $result);
    }

    public function testVisitorWithoutTheLinkTokenIsRefused(): void
    {
        self::assertNull($this->coverLetter($this->invitation(), $this->assignment(), []));
    }

    public function testOtherAccountWithoutTheLinkTokenIsRefused(): void
    {
        $this->logIn(self::OTHER_UID);

        self::assertNull($this->coverLetter($this->invitation(), $this->assignment(), []));
    }

    public function testLegacyInvitationWithoutAccountKeepsTheEmailCheck(): void
    {
        $invitation = $this->invitation(rowSecret: null);
        $assignment = $this->assignment(tmpUser: true);

        self::assertSame(self::EXPECTED, $this->coverLetter($invitation, $assignment, ['tmp' => md5(self::TMP_EMAIL)], $this->tmpUser()));
        self::assertNull($this->coverLetter($invitation, $assignment, ['tmp' => md5('other@example.org')], $this->tmpUser()));
    }

    /**
     * The page of such an invitation is shown to anyone holding its id: its files are kept for the invitee
     */
    public function testLegacyInvitationWithAccountRequiresTheInviteeLoggedIn(): void
    {
        $invitation = $this->invitation(rowSecret: null);

        self::assertNull($this->coverLetter($invitation, $this->assignment(), []));

        $this->logIn(self::OTHER_UID);
        self::assertNull($this->coverLetter($invitation, $this->assignment(), []));

        $this->logIn(self::INVITED_UID);
        self::assertSame(self::EXPECTED, $this->coverLetter($invitation, $this->assignment(), []));
    }

    // -------------------------------------------------------------------------
    // invitation and paper no longer open
    // -------------------------------------------------------------------------

    public function testExpiredInvitationIsRefused(): void
    {
        self::assertNull($this->coverLetter($this->invitation(expired: true), $this->assignment(), ['token' => self::linkToken()]));
    }

    public function testAnsweredInvitationIsRefused(): void
    {
        self::assertNull($this->coverLetter($this->invitation(answered: true), $this->assignment(), ['token' => self::linkToken()]));
    }

    public function testPaperNoLongerToBeReviewedIsRefused(): void
    {
        $this->controller->paper = $this->paper(accepted: true);

        self::assertNull($this->coverLetter($this->invitation(), $this->assignment(), ['token' => self::linkToken()]));
    }

    // -------------------------------------------------------------------------
    // the requested comment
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
     * @dataProvider refusedCommentProvider
     * @param array<string, mixed>|null $comment
     * @param array<string, string> $params
     */
    public function testOnlyTheCoverLetterOfTheInvitedVersionIsServed(?array $comment, array $params): void
    {
        $this->controller->comment = $comment;

        self::assertNull($this->coverLetter($this->invitation(), $this->assignment(), $params + ['token' => self::linkToken()]));
        self::assertSame([[AccessLog::NOT_FOUND_MASKED, 'invitation_file']], $this->loggedEvents());
    }
}
