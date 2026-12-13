<?php

declare(strict_types=1);

namespace unit\modules\journal\controllers;

use Ccsd_View_Helper_Message;
use Episciences\Security\AccessLog;
use Episciences_Acl;
use Episciences_Comment;
use Episciences_CommentsManager;
use Episciences_Paper;
use Episciences_Paper_Conflict;
use Episciences_Review;
use PHPUnit\Framework\Attributes\DataProvider;
use unit\library\Episciences\Security\SecurityLogCaptureTrait;
use unit\modules\ControllerTestCase;
use unit\modules\support\DispatchResult;
use Zend_Controller_Action_Helper_FlashMessenger;
use Zend_Controller_Action_Helper_ViewRenderer;
use Zend_Controller_Action_HelperBroker;
use Zend_Controller_Front;
use Zend_Form;

// Parent of the controller declared below
require_once APPLICATION_PATH . '/modules/journal/controllers/CommentsController.php';

/**
 * Cover letter pages (comments/editcomment, comments/addcomment): who may edit which comment.
 *
 * The actions run for real on programmed rows: writes are recorded, and the notification
 * of the managers is replaced by a recording one (no mail is sent).
 */
final class CommentsControllerEditCommentTest extends ControllerTestCase
{
    use SecurityLogCaptureTrait;

    private const int DOCID = 1234;
    private const int PCID = 5678;
    private const int OWNER_UID = 1111;
    private const int EDITOR_UID = 3333;
    private const int OTHER_RVID = RVID + 1;
    /** Journal setting: the cover letter is a text, without file (no upload to send) */
    private const array TEXT_ONLY_COVER_LETTER = [
        Episciences_Review::SETTING_COVER_LETTER_REQUIREMENT => Episciences_Review::COVER_LETTER_REQUIREMENT_DISABLED,
    ];

    /** @var array<mixed> */
    private array $previousFiles = [];

    public static function setUpBeforeClass(): void
    {
        if (function_exists('defineVendorJsLibraries')) {
            defineVendorJsLibraries();
        }
    }

    protected function setUp(): void
    {
        self::loadController('journal', 'CommentsController');

        // No uploaded file: nothing is written in the paper directory
        $this->previousFiles = $_FILES;
        $_FILES = [];
        NotifyingCommentsController::$notifiedComments = [];

        Episciences_CommentsManager::getCachePool()->clear();
        $this->clearFlashMessages();

        // The view is shared by the controllers: a form assigned by an earlier test is not read by this one
        /** @var Zend_Controller_Action_Helper_ViewRenderer $viewRenderer */
        $viewRenderer = Zend_Controller_Action_HelperBroker::getStaticHelper('ViewRenderer');
        $viewRenderer->view?->clearVars();

        $router = Zend_Controller_Front::getInstance()->getRouter();
        if (!$router->hasRoute('default')) {
            $router->addDefaultRoutes();
        }
    }

    protected function tearDown(): void
    {
        $_FILES = $this->previousFiles;
        $this->clearFlashMessages();
    }

    // ------------------------------------------------------------------
    // editcomment
    // ------------------------------------------------------------------

    public function testAuthorOpensTheFormOfTheirCoverLetter(): void
    {
        $this->givenJournal();
        $this->givenPaper();
        $this->givenComment(Episciences_CommentsManager::TYPE_AUTHOR_COMMENT, self::OWNER_UID);
        $this->logInAsOwner();

        $result = $this->editComment(self::PCID);

        self::assertNull($result->redirectUrl());
        self::assertInstanceOf(Zend_Form::class, $result->view?->edit_comment_form);
        self::assertSame([], $this->loggedEvents());
    }

    /**
     * @return array<string, array{int}>
     */
    public static function notEditableTypes(): array
    {
        return [
            'editor comment' => [Episciences_CommentsManager::TYPE_EDITOR_COMMENT],
            'suggestion to accept' => [Episciences_CommentsManager::TYPE_SUGGESTION_ACCEPTATION],
            'suggestion to refuse' => [Episciences_CommentsManager::TYPE_SUGGESTION_REFUS],
            'suggestion to ask a new version' => [Episciences_CommentsManager::TYPE_SUGGESTION_NEW_VERSION],
        ];
    }

    #[DataProvider('notEditableTypes')]
    public function testCoverLetterIsTheOnlyEditableCommentType(int $type): void
    {
        $this->givenJournal();
        $this->givenPaper();
        $this->givenComment($type, self::EDITOR_UID);
        $this->logInAsOwner();

        $result = $this->editComment(self::PCID);
        $messages = $this->flashMessages(Ccsd_View_Helper_Message::MSG_ERROR);
        $unknown = $this->editComment(self::PCID + 1);

        // Answered as an unknown comment
        self::assertSame('/', $result->redirectUrl());
        self::assertSame($unknown->redirectUrl(), $result->redirectUrl());
        self::assertSame(['Le commentaire demandé n’existe pas.'], $messages);
        self::assertSame($messages, $this->flashMessages(Ccsd_View_Helper_Message::MSG_ERROR));
        self::assertNull($result->view?->edit_comment_form);
        self::assertSame(
            [
                [AccessLog::NOT_FOUND_MASKED, 'comment_not_in_journal', self::PCID],
                [AccessLog::NOT_FOUND_MASKED, 'comment_not_in_journal', self::PCID + 1],
            ],
            $this->loggedEvents('reason', 'pcid')
        );
        $this->assertNothingWritten();
    }

    public function testCoverLetterIsNotEditableWithADeclaredConflictOfInterest(): void
    {
        $this->givenJournal([Episciences_Review::SETTING_SYSTEM_IS_COI_ENABLED => '1']);
        $this->givenPaper();
        $this->givenComment(Episciences_CommentsManager::TYPE_AUTHOR_COMMENT, self::OWNER_UID);
        $this->givenConflictAnswer(Episciences_Paper_Conflict::AVAILABLE_ANSWER['yes']);
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_SECRETARY]);

        $result = $this->editComment(self::PCID);

        self::assertSame('/paper/submitted', $result->redirectUrl());
        self::assertNull($result->view?->edit_comment_form);
        self::assertSame([[AccessLog::ACCESS_REDIRECTED, 'not_comment_author']], $this->loggedEvents());
        $this->assertNothingWritten();
    }

    public function testSecretaryWithoutConflictOfInterestOpensTheCoverLetterForm(): void
    {
        $this->givenJournal([Episciences_Review::SETTING_SYSTEM_IS_COI_ENABLED => '1']);
        $this->givenPaper();
        $this->givenComment(Episciences_CommentsManager::TYPE_AUTHOR_COMMENT, self::OWNER_UID);
        $this->givenConflictAnswer(Episciences_Paper_Conflict::AVAILABLE_ANSWER['no']);
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_SECRETARY]);

        $result = $this->editComment(self::PCID);

        self::assertNull($result->redirectUrl());
        self::assertInstanceOf(Zend_Form::class, $result->view?->edit_comment_form);
        self::assertSame([], $this->loggedEvents());
    }

    public function testCoverLetterIsEditableByItsAuthorAndTheSecretariesOnly(): void
    {
        $this->givenJournal();
        $this->givenPaper();
        $this->givenComment(Episciences_CommentsManager::TYPE_AUTHOR_COMMENT, self::OWNER_UID);
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_EDITOR]);

        $result = $this->editComment(self::PCID, ['author_comment' => 'Updated cover letter']);

        self::assertSame('/paper/submitted', $result->redirectUrl());
        self::assertNull($result->view?->edit_comment_form);
        self::assertSame([[AccessLog::ACCESS_REDIRECTED, 'not_comment_author']], $this->loggedEvents());
        $this->assertNothingWritten();
    }

    public function testCommentOfAPaperOfAnotherJournalIsAnsweredAsAnUnknownOne(): void
    {
        $this->givenJournal();
        $this->givenPaper(self::OTHER_RVID);
        $this->givenComment(Episciences_CommentsManager::TYPE_AUTHOR_COMMENT, self::OWNER_UID);
        $this->logInAsOwner();

        $otherJournal = $this->editComment(self::PCID);
        $otherJournalMessages = $this->flashMessages(Ccsd_View_Helper_Message::MSG_ERROR);
        $unknown = $this->editComment(self::PCID + 1);

        self::assertSame('/', $otherJournal->redirectUrl());
        self::assertSame($otherJournal->redirectUrl(), $unknown->redirectUrl());
        self::assertSame($otherJournalMessages, $this->flashMessages(Ccsd_View_Helper_Message::MSG_ERROR));
        self::assertSame(
            [
                [AccessLog::NOT_FOUND_MASKED, 'comment_not_in_journal', self::PCID],
                [AccessLog::NOT_FOUND_MASKED, 'comment_not_in_journal', self::PCID + 1],
            ],
            $this->loggedEvents('reason', 'pcid')
        );
        $this->assertNothingWritten();
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function invalidIds(): array
    {
        return [
            'zero' => ['0'],
            'negative' => ['-5'],
            'not a number' => ['abc'],
            'number followed by text' => ['5678abc'],
            'array' => [[self::PCID]],
        ];
    }

    #[DataProvider('invalidIds')]
    public function testInvalidCommentIdIsAnsweredAsAnUnknownComment(mixed $pcid): void
    {
        $this->givenJournal();
        $this->givenPaper();
        $this->givenComment(Episciences_CommentsManager::TYPE_AUTHOR_COMMENT, self::OWNER_UID);
        $this->logInAsOwner();

        $result = $this->editComment($pcid);

        self::assertSame('/', $result->redirectUrl());
        self::assertSame([[AccessLog::NOT_FOUND_MASKED, 'comment_not_in_journal', null]], $this->loggedEvents('reason', 'pcid'));
        self::assertSame([], $this->db->selects(), 'no lookup');
    }

    public function testAuthorSavesTheirCoverLetter(): void
    {
        $this->givenJournal(self::TEXT_ONLY_COVER_LETTER);
        $this->givenPaper();
        $this->givenComment(Episciences_CommentsManager::TYPE_AUTHOR_COMMENT, self::OWNER_UID);
        $this->logInAsOwner();

        $result = $this->editComment(self::PCID, ['author_comment' => 'Updated cover letter']);

        self::assertSame(APPLICATION_URL . '/paper/view/id/' . self::DOCID, $result->redirectUrl());
        $this->assertCoverLetterUpdated('Updated cover letter');
        self::assertSame(['Vos changements ont été enregistrés.'], $this->flashMessages('success'));
        self::assertSame([], $this->loggedEvents());
    }

    public function testUnchangedCoverLetterIsNotSavedAgain(): void
    {
        $this->givenJournal(self::TEXT_ONLY_COVER_LETTER);
        $this->givenPaper();
        $this->givenComment(Episciences_CommentsManager::TYPE_AUTHOR_COMMENT, self::OWNER_UID);
        $this->logInAsOwner();

        $result = $this->editComment(self::PCID, ['author_comment' => 'Initial message']);

        self::assertSame(APPLICATION_URL . '/paper/view/id/' . self::DOCID, $result->redirectUrl());
        $this->assertNothingWritten();
        self::assertSame([], $this->flashMessages('success'));
    }

    public function testSecretaryWithoutConflictOfInterestSavesTheCoverLetter(): void
    {
        $this->givenJournal(self::TEXT_ONLY_COVER_LETTER + [Episciences_Review::SETTING_SYSTEM_IS_COI_ENABLED => '1']);
        $this->givenPaper();
        $this->givenComment(Episciences_CommentsManager::TYPE_AUTHOR_COMMENT, self::OWNER_UID);
        $this->givenConflictAnswer(Episciences_Paper_Conflict::AVAILABLE_ANSWER['no']);
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_SECRETARY]);

        $result = $this->editComment(self::PCID, ['author_comment' => 'Updated cover letter']);

        self::assertSame(APPLICATION_URL . '/administratepaper/view/id/' . self::DOCID, $result->redirectUrl());
        $this->assertCoverLetterUpdated('Updated cover letter');
        self::assertSame([], $this->loggedEvents());
    }

    // ------------------------------------------------------------------
    // addcomment
    // ------------------------------------------------------------------

    public function testAuthorAddsACoverLetter(): void
    {
        $this->givenJournal(self::TEXT_ONLY_COVER_LETTER);
        $this->givenPaper();
        $this->logInAsOwner();

        $result = $this->addComment(self::DOCID, ['author_comment' => 'New cover letter']);

        self::assertSame(APPLICATION_URL . '/paper/view/id/' . self::DOCID, $result->redirectUrl());
        $comments = array_values(array_filter(
            $this->db->inserts(),
            static fn(array $insert): bool => $insert['table'] === T_PAPER_COMMENTS
        ));
        self::assertCount(1, $comments);
        self::assertSame(Episciences_CommentsManager::TYPE_AUTHOR_COMMENT, $comments[0]['values']['TYPE']);
        self::assertSame(self::DOCID, $comments[0]['values']['DOCID']);
        self::assertSame(self::OWNER_UID, $comments[0]['values']['UID']);
        self::assertSame('New cover letter', $comments[0]['values']['MESSAGE']);
        self::assertSame(['New cover letter'], NotifyingCommentsController::$notifiedComments);
        self::assertSame(['Vos changements ont été enregistrés.'], $this->flashMessages('success'));
    }

    #[DataProvider('invalidIds')]
    public function testInvalidPaperIdIsAnsweredAsAnUnknownPaper(mixed $docId): void
    {
        $this->givenJournal();
        $this->givenPaper();
        $this->logInAsOwner();

        $result = $this->addComment($docId);

        self::assertSame('/', $result->redirectUrl());
        self::assertSame([[AccessLog::NOT_FOUND_MASKED, 'paper_not_in_journal', null]], $this->loggedEvents('reason', 'docid'));
        self::assertSame([], $this->db->selects(), 'no lookup');
    }

    public function testCoverLetterIsNotAddedToAPaperOfAnotherJournal(): void
    {
        $this->givenJournal();
        $this->givenPaper(self::OTHER_RVID);
        $this->logInAsOwner();

        $result = $this->addComment(self::DOCID, ['author_comment' => 'New cover letter']);

        self::assertSame('/', $result->redirectUrl());
        self::assertSame([[AccessLog::NOT_FOUND_MASKED, 'paper_not_in_journal', self::DOCID]], $this->loggedEvents('reason', 'docid'));
        $this->assertNothingWritten();
    }

    public function testCoverLetterIsAddedByTheAuthorAndTheSecretariesOnly(): void
    {
        $this->givenJournal();
        $this->givenPaper();
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_EDITOR]);

        $result = $this->addComment(self::DOCID, ['author_comment' => 'New cover letter']);

        self::assertSame('/paper/submitted', $result->redirectUrl());
        self::assertNull($result->view?->form);
        self::assertSame([[AccessLog::ACCESS_REDIRECTED, 'not_comment_author']], $this->loggedEvents());
        $this->assertNothingWritten();
    }

    public function testCoverLetterIsNotAddedWithADeclaredConflictOfInterest(): void
    {
        $this->givenJournal([Episciences_Review::SETTING_SYSTEM_IS_COI_ENABLED => '1']);
        $this->givenPaper();
        $this->givenConflictAnswer(Episciences_Paper_Conflict::AVAILABLE_ANSWER['yes']);
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_SECRETARY]);

        $result = $this->addComment(self::DOCID);

        self::assertSame('/paper/submitted', $result->redirectUrl());
        self::assertNull($result->view?->form);
        self::assertSame([[AccessLog::ACCESS_REDIRECTED, 'not_comment_author']], $this->loggedEvents());
    }

    public function testAuthorOpensTheFormToAddACoverLetter(): void
    {
        $this->givenJournal();
        $this->givenPaper();
        $this->logInAsOwner();

        $result = $this->addComment(self::DOCID);

        self::assertNull($result->redirectUrl());
        self::assertInstanceOf(Zend_Form::class, $result->view?->form);
        self::assertSame([], $this->loggedEvents());
    }

    // ------------------------------------------------------------------
    // Fixtures & helpers
    // ------------------------------------------------------------------

    /**
     * GET without post values, POST with a valid request token otherwise
     * @param array<string, mixed> $post
     */
    private function editComment(mixed $pcid, array $post = []): DispatchResult
    {
        $params = ['pcid' => $pcid];
        $request = $post === [] ? $this->getRequest([], $params) : $this->postRequest($post, true, $params);

        return $this->dispatch(NotifyingCommentsController::class, 'editcomment', $request->setControllerName('comments'));
    }

    /**
     * @param array<string, mixed> $post
     */
    private function addComment(mixed $docId, array $post = []): DispatchResult
    {
        $params = ['docid' => $docId];
        $request = $post === [] ? $this->getRequest([], $params) : $this->postRequest($post, true, $params);

        return $this->dispatch(NotifyingCommentsController::class, 'addcomment', $request->setControllerName('comments'));
    }

    private function logInAsOwner(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_AUTHOR], self::OWNER_UID);
    }

    /**
     * Paper of journal $rvid, found only by a lookup in that journal
     */
    private function givenPaper(int $rvid = RVID): void
    {
        $row = [
            'DOCID' => self::DOCID,
            'PAPERID' => self::DOCID,
            'RVID' => $rvid,
            'VID' => 0,
            'SID' => 0,
            'UID' => self::OWNER_UID,
            'STATUS' => Episciences_Paper::STATUS_SUBMITTED,
            'VERSION' => 1,
            'IDENTIFIER' => '42',
            'REPOID' => 1,
            'DOI' => '',
            'FLAG' => 'submitted',
            'WHEN' => '2026-01-01 00:00:00',
            'SUBMISSION_DATE' => '2026-01-01 00:00:00',
            'MODIFICATION_DATE' => '2026-01-01 00:00:00',
        ];

        $this->db->respondTo('/FROM `PAPERS`/', static function (string $sql) use ($row, $rvid): array {
            $inJournal = preg_match('/RVID = (\d+)/', $sql, $matches) !== 1 || (int)$matches[1] === $rvid;
            $isDocument = preg_match('/DOCID = (\d+)/', $sql, $docMatches) !== 1 || (int)$docMatches[1] === self::DOCID;

            return $inJournal && $isDocument ? [$row] : [];
        });
    }

    private function givenComment(int $type, int $uid): void
    {
        $row = [
            'PCID' => self::PCID,
            'PARENTID' => null,
            'TYPE' => $type,
            'DOCID' => self::DOCID,
            'UID' => $uid,
            'SCREEN_NAME' => 'Ada Lovelace',
            'MESSAGE' => 'Initial message',
            'FILE' => null,
            'OPTIONS' => null,
            'DEADLINE' => null,
            'WHEN' => '2026-01-01 00:00:00',
        ];

        $this->db->respondTo('/FROM `' . preg_quote(T_PAPER_COMMENTS, '/') . '`/', static function (string $sql) use ($row): array {
            return str_contains($sql, 'PCID = ' . self::PCID . ' ') || str_contains($sql, "PCID = '" . self::PCID . "'") ? [$row] : [];
        });
    }

    private function givenConflictAnswer(string $answer): void
    {
        $this->db->respondTo('/FROM `paper_conflicts`/', [[
            'cid' => 1,
            'paper_id' => self::DOCID,
            'by' => self::UID,
            'answer' => $answer,
            'date' => '2026-01-01 00:00:00',
            'SCREEN_NAME' => 'Ada Lovelace',
        ]]);
    }

    private function assertNothingWritten(): void
    {
        self::assertSame([], NotifyingCommentsController::$notifiedComments, 'nobody notified');
        self::assertSame([], $this->db->inserts(), 'nothing inserted');
        self::assertSame([], $this->db->updates(), 'nothing updated');
        self::assertSame([], $this->db->deletes(), 'nothing deleted');
    }

    private function assertCoverLetterUpdated(string $message): void
    {
        $updates = array_values(array_filter(
            $this->db->updates(),
            static fn(array $update): bool => $update['table'] === T_PAPER_COMMENTS
        ));
        self::assertCount(1, $updates);
        self::assertSame($message, $updates[0]['values']['MESSAGE']);
        self::assertSame(['PCID = ?' => self::PCID], $updates[0]['where']);
        self::assertSame([], array_filter(
            $this->db->inserts(),
            static fn(array $insert): bool => $insert['table'] === T_PAPER_COMMENTS
        ), 'no new comment');
        self::assertSame([$message], NotifyingCommentsController::$notifiedComments);
    }

    /**
     * @return list<string>
     */
    private function flashMessages(string $namespace): array
    {
        /** @var Zend_Controller_Action_Helper_FlashMessenger $messenger */
        $messenger = Zend_Controller_Action_HelperBroker::getStaticHelper('FlashMessenger');
        $messages = array_values(array_merge(
            $messenger->getMessages($namespace),
            $messenger->getCurrentMessages($namespace)
        ));
        $messenger->clearMessages($namespace);
        $messenger->clearCurrentMessages($namespace);

        /** @var list<string> $messages */
        return $messages;
    }

    private function clearFlashMessages(): void
    {
        foreach ([Ccsd_View_Helper_Message::MSG_ERROR, 'warning', 'success', 'error'] as $namespace) {
            $this->flashMessages($namespace);
        }
    }
}

/**
 * Records the comments whose managers would be notified, instead of sending the mails
 */
final class NotifyingCommentsController extends \CommentsController
{
    /** @var list<string|null> message of each comment notified */
    public static array $notifiedComments = [];

    /**
     * @param array<mixed> $tags
     * @param array<mixed> $additionalAttachments
     * @param array<mixed> $options
     */
    #[\Override]
    protected function newCommentNotifyManager(Episciences_Paper $paper, Episciences_Comment $oComment, array $tags = [], array $additionalAttachments = [], array $options = []): bool
    {
        self::$notifiedComments[] = $oComment->getMessage();

        return true;
    }
}
