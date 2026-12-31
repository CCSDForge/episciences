<?php

declare(strict_types=1);

namespace unit\modules\journal\controllers;

use Episciences\Files\UploadedFileToken;
use Episciences\Security\AccessLog;
use Episciences_Acl;
use Episciences_CommentsManager;
use Episciences_Csrf_Helper;
use Episciences_Paper;
use Episciences_Rating_Criterion;
use Episciences_Rating_Manager;
use Episciences_Rating_Report;
use Episciences_Repositories;
use Episciences_Review;
use Episciences_Submit;
use Episciences_User_Assignment;
use Episciences_User_AssignmentsManager;
use PaperController;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use unit\library\Episciences\Security\SecurityLogCaptureTrait;
use unit\modules\ControllerTestCase;
use Zend_Controller_Action_HelperBroker;
use Zend_Controller_Front;
use Zend_Registry;
use Zend_View;

require_once dirname(__DIR__, 3) . '/library/Episciences/Security/SecurityLogCaptureTrait.php';

/**
 * Request token checks on PaperController forms and views:
 * saveanswer, savetmpversion, rating (comment + rating grid), and view
 * (copy-editing reply forms and arXiv paper password form).
 */
final class PaperFormsRequestGuardTest extends ControllerTestCase
{
    use SecurityLogCaptureTrait;

    private const DOCID = 1234;
    private const PCID = 5678;
    private const OWNER_UID = 1111;

    private ?string $createdReportDocDir = null;

    public static function setUpBeforeClass(): void
    {
        if (function_exists('defineVendorJsLibraries')) {
            defineVendorJsLibraries();
        }
    }

    protected function setUp(): void
    {
        self::loadController('journal', 'PaperController');
        Episciences_CommentsManager::getCachePool()->clear();
        Episciences_User_AssignmentsManager::getCachePool()->clear();
        $this->clearFlashMessages();
        $this->ensureDefaultRoutes();
        // a session token exists, as on any page displaying these forms: a rejected token is missing or mismatched
        $this->requestToken();
    }

    protected function tearDown(): void
    {
        if ($this->createdReportDocDir !== null && is_dir($this->createdReportDocDir)) {
            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($this->createdReportDocDir, RecursiveDirectoryIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST
            );
            /** @var SplFileInfo $item */
            foreach ($iterator as $item) {
                if ($item->isDir()) {
                    rmdir($item->getPathname());
                } else {
                    unlink($item->getPathname());
                }
            }
            rmdir($this->createdReportDocDir);
            $this->createdReportDocDir = null;
        }

        $this->clearFlashMessages();
    }

    // ------------------------------------------------------------------
    // Form builders & view rendering
    // ------------------------------------------------------------------

    public function testAnswerRevisionFormContainsSessionRequestToken(): void
    {
        $form = Episciences_CommentsManager::answerRevisionForm();
        $element = $form->getElement('csrf_token');

        self::assertNotNull($element);
        self::assertSame($this->requestToken(), $element->getValue());
        self::assertTrue((bool)$element->getIgnore());
    }

    public function testRatingFormContainsSessionRequestToken(): void
    {
        $report = new Episciences_Rating_Report();
        $report->setCriteria([
            new Episciences_Rating_Criterion([
                'id' => 'item_0',
                'type' => 'criterion',
                'visibility' => 'editors',
                'comment_setting' => 1,
            ]),
        ]);

        $form = Episciences_Rating_Manager::getRatingForm($report);

        self::assertNotNull($form);
        $element = $form->getElement('csrf_token');
        self::assertNotNull($element);
        self::assertSame($this->requestToken(), $element->getValue());
    }

    public function testTmpVersionFormIncludesTokenWithoutBreakingAttachmentIds(): void
    {
        $this->givenJournal();
        $this->givenPaper(Episciences_Paper::STATUS_WAITING_FOR_MINOR_REVISION, (int)Episciences_Repositories::ARXIV_REPO_ID, self::OWNER_UID);

        $oComment = new \Episciences_Comment([
            'PCID' => self::PCID,
            'DOCID' => self::DOCID,
            'TYPE' => Episciences_CommentsManager::TYPE_REVISION_REQUEST,
        ]);

        $form = Episciences_Submit::getTmpVersionForm($oComment);
        $element = $form->getElement('csrf_token');

        self::assertNotNull($element);
        self::assertSame($this->requestToken(), $element->getValue());

        $html = $form->render($this->journalView());

        self::assertStringContainsString('name="csrf_token"', $html);
        self::assertStringContainsString('id="attachments-' . self::PCID . '"', $html);
        self::assertStringContainsString('paperCommentId = ' . self::PCID . ';', $html);

        // The required file is announced on the button adding the files
        self::assertStringContainsString('data-file-required="1"', $html);
        self::assertStringContainsString(
            'aria-describedby="file-required-' . self::PCID . ' file-required-error-' . self::PCID . ' help-block-' . self::PCID . '"',
            $html
        );
        self::assertStringContainsString('id="file-required-' . self::PCID . '"', $html);
        self::assertStringContainsString('id="file-required-error-' . self::PCID . '"', $html);
        self::assertStringContainsString('data-message="' . PaperController::TMP_VERSION_FILE_REQUIRED_MESSAGE . '"', $html);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}> posted attachments
     */
    public static function missingTmpVersionFiles(): iterable
    {
        yield 'no attachments' => [[]];
        yield 'empty list' => [['attachments' => []]];
        yield 'not a list' => [['attachments' => 'article.pdf']];
    }

    /**
     * @dataProvider missingTmpVersionFiles
     * @param array<string, mixed> $attachments
     */
    public function testTmpVersionWithoutFileIsNotRecorded(array $attachments): void
    {
        $this->givenRevisionRequestOfOwnPaper();

        $request = $this->postRequest(['comment' => 'My answer'] + $attachments, true)->setQuery(['docid' => self::DOCID, 'pcid' => self::PCID]);

        $result = $this->dispatch(PaperController::class, 'savetmpversion', $request);

        self::assertSame('/paper/view?id=' . self::DOCID, $result->redirectUrl());
        self::assertSame([PaperController::TMP_VERSION_FILE_REQUIRED_MESSAGE], $this->flashMessages(PaperController::ERROR));
        self::assertSame([], $this->db->inserts(), 'no answer nor version is inserted');
        self::assertSame([], $this->db->updates(), 'the previous version stays current');
    }

    public function testTmpVersionWithAnUploadedFileIsRecorded(): void
    {
        // The confirmation mail gives the authors of the paper
        $this->givenRevisionRequestOfOwnPaper(
            '<record><metadata><oai_dc:dc xmlns:oai_dc="http://www.openarchives.org/OAI/2.0/oai_dc/" xmlns:dc="http://purl.org/dc/elements/1.1/">'
            . '<dc:title>A paper</dc:title><dc:creator>Lovelace, Ada</dc:creator></oai_dc:dc></metadata></record>'
        );
        $folder = REVIEW_FILES_PATH . self::DOCID . '/tmp/';
        self::assertDirectoryDoesNotExist(REVIEW_FILES_PATH . self::DOCID);
        mkdir($folder, 0777, true);
        $this->createdReportDocDir = REVIEW_FILES_PATH . self::DOCID;
        file_put_contents($folder . 'article.pdf', '%PDF-1.4');

        $request = $this->postRequest([
            'comment' => 'My answer',
            'attachments' => ['article.pdf'],
            UploadedFileToken::POST_KEY => [(new UploadedFileToken(self::OWNER_UID))->sign($folder, 'article.pdf')],
        ], true)->setQuery(['docid' => self::DOCID, 'pcid' => self::PCID]);

        $this->dispatch(PaperController::class, 'savetmpversion', $request);

        self::assertSame([], $this->flashMessages(PaperController::ERROR));
        $answers = array_values(array_filter(
            $this->db->inserts(),
            static fn(array $insert): bool => $insert['table'] === T_PAPER_COMMENTS
        ));
        self::assertCount(1, $answers);
        self::assertSame(Episciences_CommentsManager::TYPE_REVISION_ANSWER_TMP_VERSION, $answers[0]['values']['TYPE']);
        self::assertSame('["article.pdf"]', $answers[0]['values']['FILE']);
    }

    public function testCopyEditingReplyFormIncludesTokenWithoutBreakingAttachmentIds(): void
    {
        $paper = new Episciences_Paper([
            'DOCID' => self::DOCID,
            'PAPERID' => self::DOCID,
            'RVID' => RVID,
            'UID' => self::OWNER_UID,
            'STATUS' => Episciences_Paper::STATUS_CE_WAITING_FOR_AUTHOR_SOURCES,
        ]);

        $comments = [
            self::PCID => [
                'PCID' => self::PCID,
                'DOCID' => self::DOCID,
                'UID' => 2222,
                'TYPE' => Episciences_CommentsManager::TYPE_WAITING_FOR_AUTHOR_SOURCES_REQUEST,
                'MESSAGE' => 'Please upload sources',
            ],
        ];

        $forms = Episciences_CommentsManager::getCopyEditingReplyForms($comments, $paper);

        self::assertIsArray($forms);
        self::assertArrayHasKey(self::PCID, $forms);

        $form = $forms[self::PCID];
        $element = $form->getElement('csrf_token');
        self::assertNotNull($element);
        self::assertSame($this->requestToken(), $element->getValue());

        $html = $form->render($this->journalView());

        self::assertStringContainsString('name="csrf_token"', $html);
        self::assertStringContainsString('id="attachments-element-ce-' . self::PCID . '"', $html);
        self::assertStringContainsString('id="ce_reply_' . self::PCID . '"', $html);
    }

    public function testPaperPasswordFormPartialRendersRequestToken(): void
    {
        $paper = $this->createMock(Episciences_Paper::class);
        $paper->method('isOwner')->willReturn(true);

        $view = $this->journalView();
        $view->paper = $paper;
        $view->review = $this->createMock(Episciences_Review::class);
        $view->displayPaperPasswordBloc = true;
        $view->paperPassword = '';

        $html = $view->render('partials/paper_password_form.phtml');

        self::assertStringContainsString(
            '<input type="hidden" name="csrf_token" value="' . $this->requestToken() . '">',
            $html
        );
    }

    // ------------------------------------------------------------------
    // saveanswer & savetmpversion
    // ------------------------------------------------------------------

    /**
     * @return iterable<string, array{string}>
     */
    public static function revisionAnswerActions(): iterable
    {
        yield 'saveanswer' => ['saveanswer'];
        yield 'savetmpversion' => ['savetmpversion'];
    }

    /**
     * @dataProvider revisionAnswerActions
     */
    public function testSaveAnswerAndSaveTmpVersionRefuseGetWith405(string $action): void
    {
        $this->givenRevisionRequestOfOwnPaper();

        $result = $this->dispatch(PaperController::class, $action, $this->getRequest(['docid' => self::DOCID, 'pcid' => self::PCID]));

        self::assertSame(405, $result->statusCode());
        self::assertNull($result->redirectUrl());
        self::assertSame([], $this->flashMessages(PaperController::ERROR), 'no token message for a wrong method');
        self::assertSame([], $this->db->inserts(), 'nothing is inserted');
        self::assertSame([], $this->db->updates(), 'nothing is updated');
    }

    /**
     * @return iterable<string, array{string, ?string, string, string}> action, submitted csrf_token, message, logged reason
     */
    public static function rejectedRevisionAnswerRequests(): iterable
    {
        // data providers run before setUp()
        self::loadController('journal', 'PaperController');

        yield 'saveanswer without token' => ['saveanswer', null, PaperController::EXPIRED_TOKEN_ANSWER_MESSAGE, AccessLog::REASON_CSRF_MISSING];
        yield 'saveanswer with invalid token' => ['saveanswer', 'invalid-token', PaperController::EXPIRED_TOKEN_ANSWER_MESSAGE, AccessLog::REASON_CSRF_MISMATCH];
        yield 'savetmpversion without token' => ['savetmpversion', null, PaperController::EXPIRED_TOKEN_NEW_VERSION_MESSAGE, AccessLog::REASON_CSRF_MISSING];
        yield 'savetmpversion with invalid token' => ['savetmpversion', 'invalid-token', PaperController::EXPIRED_TOKEN_NEW_VERSION_MESSAGE, AccessLog::REASON_CSRF_MISMATCH];
    }

    /**
     * @dataProvider rejectedRevisionAnswerRequests
     */
    public function testSaveAnswerAndSaveTmpVersionRejectMissingOrInvalidToken(string $action, ?string $token, string $message, string $reason): void
    {
        $this->givenRevisionRequestOfOwnPaper();

        $post = ['comment' => 'My answer'];
        if ($token !== null) {
            $post['csrf_token'] = $token;
        }
        $request = $this->postRequest($post)->setQuery(['docid' => self::DOCID, 'pcid' => self::PCID]);

        $result = $this->dispatch(PaperController::class, $action, $request);

        self::assertNotNull($result->redirectUrl());
        self::assertStringContainsString('paper/view?id=' . self::DOCID, $result->redirectUrl());
        self::assertSame([$message], $this->flashMessages(PaperController::ERROR));
        self::assertSame([[AccessLog::CSRF_FAILED, $reason]], $this->loggedEvents());
        self::assertSame([], $this->db->inserts(), 'nothing is inserted');
        self::assertSame([], $this->db->updates(), 'nothing is updated');
    }

    public function testSaveTmpVersionWithAnAttachmentNotUploadedRedirectsToThePaperPage(): void
    {
        $this->givenRevisionRequestOfOwnPaper();

        // an empty name is sent back by es.fileupload.js when the upload failed
        $request = $this->postRequest(['comment' => 'My answer', 'attachments' => ['']], true)
            ->setQuery(['docid' => self::DOCID, 'pcid' => self::PCID]);

        $result = $this->dispatch(PaperController::class, 'savetmpversion', $request);

        self::assertSame('/paper/view?id=' . self::DOCID, $result->redirectUrl());
        self::assertSame([], $this->db->inserts(), 'nothing is inserted');
    }

    public function testSaveNewVersionWithoutTheRequiredCoverLetterRedirectsToThePaperPage(): void
    {
        $this->givenJournal([
            Episciences_Review::SETTING_COVER_LETTER_REQUIREMENT => (string)Episciences_Review::COVER_LETTER_REQUIREMENT_REQUIRED,
        ]);
        $this->givenComment(Episciences_CommentsManager::TYPE_REVISION_REQUEST);
        $this->givenPaper(Episciences_Paper::STATUS_WAITING_FOR_MINOR_REVISION, (int)Episciences_Repositories::ARXIV_REPO_ID, self::OWNER_UID);
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_AUTHOR], self::OWNER_UID);

        $request = $this->postRequest(['comment' => 'My answer'], true)
            ->setQuery(['docid' => self::DOCID, 'pcid' => self::PCID]);

        $result = $this->dispatch(PaperController::class, 'savenewversion', $request);

        self::assertSame('/paper/view?id=' . self::DOCID, $result->redirectUrl());
        self::assertSame([], $this->db->inserts(), 'nothing is inserted');
    }

    // ------------------------------------------------------------------
    // ratingAction (postComment & rating grid)
    // ------------------------------------------------------------------

    /**
     * @return iterable<string, array{?string, string}> submitted csrf_token, logged reason
     */
    public static function rejectedRequestTokens(): iterable
    {
        yield 'missing token' => [null, AccessLog::REASON_CSRF_MISSING];
        yield 'invalid token' => ['invalid-token', AccessLog::REASON_CSRF_MISMATCH];
    }

    /**
     * @dataProvider rejectedRequestTokens
     */
    public function testRatingCommentPostWithoutValidRequestTokenIsRejectedAndLogged(?string $token, string $reason): void
    {
        $this->givenCommentableRatingPage();

        $post = [
            'postComment' => 'Enregistrer',
            'comment' => 'Reviewer note',
        ];
        if ($token !== null) {
            $post['csrf_token'] = $token;
        }

        $result = $this->dispatch(PaperController::class, 'rating', $this->postRequest($post, false, ['id' => self::DOCID]));

        self::assertSame('/paper/rating?id=' . self::DOCID, $result->redirectUrl());
        self::assertSame([PaperController::EXPIRED_TOKEN_COMMENT_MESSAGE], $this->flashMessages(PaperController::ERROR));
        self::assertSame([[AccessLog::CSRF_FAILED, $reason]], $this->loggedEvents());
        self::assertSame([], $this->db->inserts(), 'nothing is inserted');
        self::assertSame([], $this->db->updates(), 'nothing is updated');
    }

    public function testRatingPageCommentFormContainsSessionRequestToken(): void
    {
        $this->givenCommentableRatingPage();

        $result = $this->dispatch(PaperController::class, 'rating', $this->getRequest([], ['id' => self::DOCID]));

        $commentForm = $result->view?->comment_form;
        self::assertInstanceOf(\Zend_Form::class, $commentForm);
        self::assertSame($this->requestToken(), $commentForm->getElement('csrf_token')?->getValue());
        self::assertStringContainsString('name="csrf_token"', $commentForm->render($this->journalView()));
    }

    public function testRatingCommentPostWithInvalidFormHashIsNotSaved(): void
    {
        $this->givenCommentableRatingPage();

        $request = $this->postRequest([
            'postComment' => 'Enregistrer',
            'comment' => 'Reviewer note',
            'no_csrf_foo' => 'invalid-hash',
        ], true, ['id' => self::DOCID]);

        $result = $this->dispatch(PaperController::class, 'rating', $request);

        self::assertSame('/paper/rating?id=' . self::DOCID, $result->redirectUrl());
        self::assertSame(["Votre commentaire n'a pas pu être envoyé."], $this->flashMessages(PaperController::ERROR));
        self::assertSame([], $this->db->inserts(), 'nothing is inserted');
        self::assertSame([], $this->db->updates(), 'nothing is updated');
    }

    /**
     * @return iterable<string, array{string, ?string, string}> submit button, csrf_token, logged reason
     */
    public static function rejectedRatingGridRequests(): iterable
    {
        yield 'save without token' => ['submitRatingForm', null, AccessLog::REASON_CSRF_MISSING];
        yield 'save with invalid token' => ['submitRatingForm', 'invalid-token', AccessLog::REASON_CSRF_MISMATCH];
        yield 'validate without token' => ['validateRating', null, AccessLog::REASON_CSRF_MISSING];
        yield 'validate with invalid token' => ['validateRating', 'invalid-token', AccessLog::REASON_CSRF_MISMATCH];
    }

    /**
     * @dataProvider rejectedRatingGridRequests
     */
    public function testRatingGridPostRejectsMissingOrInvalidRequestToken(string $submitButton, ?string $token, string $reason): void
    {
        $this->givenJournal([
            Episciences_Review::SETTING_REVIEWERS_CAN_COMMENT_ARTICLES => '0',
            Episciences_Review::SETTING_REPOSITORIES => '[1]',
        ]);
        $this->givenPaper(Episciences_Paper::STATUS_BEING_REVIEWED, 1, self::OWNER_UID);
        $this->givenAssignment(Episciences_User_Assignment::ROLE_REVIEWER);
        $this->givenWritableRatingReport();
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_REVIEWER]);

        $post = [
            $submitButton => '1',
            'comment_item_0' => 'Attempted rating',
        ];
        if ($token !== null) {
            $post['csrf_token'] = $token;
        }

        $result = $this->dispatch(
            PaperController::class,
            'rating',
            $this->postRequest($post, false, ['id' => self::DOCID])
        );

        self::assertNull($result->redirectUrl());
        self::assertSame([PaperController::EXPIRED_TOKEN_RATING_MESSAGE], $this->flashMessages(PaperController::ERROR));
        self::assertSame([[AccessLog::CSRF_FAILED, $reason]], $this->loggedEvents());

        $ratingForm = $result->view?->rating_form;
        self::assertInstanceOf(\Zend_Form::class, $ratingForm);
        self::assertSame('Attempted rating', $ratingForm->getElement('comment_item_0')?->getValue(), 'the typed answers are displayed again');
        self::assertSame(
            $this->requestToken(),
            $ratingForm->getElement('csrf_token')?->getValue(),
            'the form can be submitted again with a valid token'
        );
        self::assertSame([], $this->db->inserts(), 'nothing is inserted');
        self::assertSame([], $this->db->updates(), 'nothing is updated');
    }

    // ------------------------------------------------------------------
    // viewAction (savePaperPassword & copy-editing reply)
    // ------------------------------------------------------------------

    /**
     * @dataProvider rejectedRequestTokens
     */
    public function testSavePaperPasswordRejectsMissingOrInvalidRequestToken(?string $token, string $reason): void
    {
        $this->givenPaperPage([
            Episciences_Review::SETTING_REPOSITORIES => '[' . Episciences_Repositories::ARXIV_REPO_ID . ']',
            Episciences_Review::SETTING_ARXIV_PAPER_PASSWORD => '1',
        ]);
        $this->givenPaper(
            Episciences_Paper::STATUS_BEING_REVIEWED,
            (int)Episciences_Repositories::ARXIV_REPO_ID,
            self::OWNER_UID
        );
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_AUTHOR], self::OWNER_UID);

        $post = [
            'savePaperPassword' => 'savePaperPassword',
            'paperPassword' => 'secret-pass',
        ];
        if ($token !== null) {
            $post['csrf_token'] = $token;
        }

        $result = $this->dispatch(
            PaperController::class,
            'view',
            $this->postRequest($post, false, ['id' => self::DOCID])
        );

        self::assertSame('/paper/view?id=' . self::DOCID, $result->redirectUrl());
        self::assertSame([PaperController::EXPIRED_TOKEN_PASSWORD_MESSAGE], $this->flashMessages(PaperController::ERROR));
        self::assertSame([[AccessLog::CSRF_FAILED, $reason]], $this->loggedEvents());
        self::assertSame([], $this->db->updates(), 'password is not saved');
    }

    /**
     * @dataProvider rejectedRequestTokens
     */
    public function testCopyEditingReplyRejectsMissingOrInvalidRequestToken(?string $token, string $reason): void
    {
        $this->givenPaperPage([
            Episciences_Review::SETTING_REPOSITORIES => '[1]',
        ]);
        $this->givenPaper(
            Episciences_Paper::STATUS_CE_WAITING_FOR_AUTHOR_SOURCES,
            1,
            self::OWNER_UID
        );
        $this->givenComment(Episciences_CommentsManager::TYPE_WAITING_FOR_AUTHOR_SOURCES_REQUEST);
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_AUTHOR], self::OWNER_UID);

        $post = [
            'ce_reply_' . self::PCID => '1',
            'comment_' . self::PCID => 'Sources attached',
            'request_comment_type' . self::PCID => (string)Episciences_CommentsManager::TYPE_WAITING_FOR_AUTHOR_SOURCES_REQUEST,
        ];
        if ($token !== null) {
            $post['csrf_token'] = $token;
        }

        $result = $this->dispatch(
            PaperController::class,
            'view',
            $this->postRequest($post, false, ['id' => self::DOCID])
        );

        self::assertSame('/paper/view?id=' . self::DOCID, $result->redirectUrl());
        self::assertSame([PaperController::EXPIRED_TOKEN_ANSWER_MESSAGE], $this->flashMessages(PaperController::ERROR));
        self::assertSame([[AccessLog::CSRF_FAILED, $reason]], $this->loggedEvents());
        self::assertSame([], $this->db->inserts(), 'nothing is inserted');
        self::assertSame([], $this->db->updates(), 'nothing is updated');
    }

    // ------------------------------------------------------------------
    // Fixtures & helpers
    // ------------------------------------------------------------------

    /**
     * @param array<string, mixed> $settings
     */
    private function givenPaperPage(array $settings): void
    {
        $this->givenJournal($settings);
        $decoded = $settings;
        if (isset($decoded[Episciences_Review::SETTING_REPOSITORIES]) && is_string($decoded[Episciences_Review::SETTING_REPOSITORIES])) {
            $decoded[Episciences_Review::SETTING_REPOSITORIES] = json_decode($decoded[Episciences_Review::SETTING_REPOSITORIES], true);
        }
        Zend_Registry::set('reviewSettings', $decoded);
    }

    private function givenRevisionRequestOfOwnPaper(?string $record = null): void
    {
        $this->givenJournal();
        $this->givenComment(Episciences_CommentsManager::TYPE_REVISION_REQUEST);
        $this->givenPaper(Episciences_Paper::STATUS_WAITING_FOR_MINOR_REVISION, (int)Episciences_Repositories::ARXIV_REPO_ID, self::OWNER_UID, $record);
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_AUTHOR], self::OWNER_UID);
    }

    private function givenCommentableRatingPage(): void
    {
        $this->givenJournal([
            Episciences_Review::SETTING_REVIEWERS_CAN_COMMENT_ARTICLES => '1',
            Episciences_Review::SETTING_REPOSITORIES => '[1]',
        ]);
        $this->givenPaper(Episciences_Paper::STATUS_BEING_REVIEWED, 1, self::OWNER_UID);
        $this->givenAssignment(Episciences_User_Assignment::ROLE_REVIEWER);
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_REVIEWER]);
    }

    private function givenPaper(int $status, int $repoid, int $ownerUid, ?string $record = null): void
    {
        $this->db->respondTo('/FROM `PAPERS`/', [[
            'DOCID' => self::DOCID,
            'PAPERID' => self::DOCID,
            'RVID' => RVID,
            'VID' => 0,
            'SID' => 0,
            'UID' => $ownerUid,
            'STATUS' => $status,
            'VERSION' => 1,
            'IDENTIFIER' => '42',
            'REPOID' => $repoid,
            'DOI' => '',
            'FLAG' => 'submitted',
            'WHEN' => '2026-01-01 00:00:00',
            'SUBMISSION_DATE' => '2026-01-01 00:00:00',
            'MODIFICATION_DATE' => '2026-01-01 00:00:00',
            'RECORD' => $record,
        ]]);
    }

    private function givenComment(int $type): void
    {
        $this->db->respondTo('/FROM `' . preg_quote(T_PAPER_COMMENTS, '/') . '`/', [[
            'PCID' => self::PCID,
            'PARENTID' => null,
            'TYPE' => $type,
            'DOCID' => self::DOCID,
            'UID' => 2222,
            'SCREEN_NAME' => 'Requester',
            'MESSAGE' => 'Comment body',
            'FILE' => null,
            'OPTIONS' => null,
            'DEADLINE' => null,
            'WHEN' => '2026-01-01 00:00:00',
        ]]);
    }

    private function givenAssignment(string $role): void
    {
        $this->db->respondTo(
            '/FROM `' . preg_quote(T_ASSIGNMENTS, '/') . '`/',
            static fn(string $sql): array => str_contains($sql, "ROLEID = '" . $role . "'") ? [[
                'UID' => self::UID,
                'ID' => 1,
                'RVID' => RVID,
                'ITEMID' => self::DOCID,
                'ITEM' => 'paper',
                'TMP_USER' => 0,
                'ROLEID' => $role,
                'STATUS' => 'active',
                'WHEN' => '2026-01-01 00:00:00',
                'DEADLINE' => null,
            ]] : []
        );
    }

    private function givenWritableRatingReport(): void
    {
        $reportDir = REVIEW_FILES_PATH . self::DOCID . '/reports/' . self::UID . '/';
        if (!is_dir($reportDir)) {
            mkdir($reportDir, 0777, true);
        }
        $xml = <<<'XML'
<?xml version="1.0" encoding="utf-8"?>
<TEI xmlns="http://www.tei-c.org/ns/1.0">
  <text>
    <body>
      <div type="criterion" xml:id="item_0">
        <head><label xml:lang="en">Criterion</label></head>
        <ab type="comment"></ab>
        <f name="visibility"><symbol value="editors"/></f>
      </div>
    </body>
  </text>
</TEI>
XML;
        file_put_contents($reportDir . 'report.xml', $xml);
        $this->createdReportDocDir = REVIEW_FILES_PATH . self::DOCID;

        $this->db->respondTo('/FROM `' . preg_quote(T_REVIEWER_REPORTS, '/') . '`/', [[
            'ID' => 1,
            'DOCID' => self::DOCID,
            'UID' => self::UID,
            'ONBEHALF_UID' => null,
            'STATUS' => Episciences_Rating_Report::STATUS_WIP,
            'CREATION_DATE' => '2026-01-01 00:00:00',
            'UPDATE_DATE' => '2026-01-01 00:00:00',
        ]]);
    }

    private function journalView(): Zend_View
    {
        $view = new Zend_View();
        \ZendX_JQuery::enableView($view);
        $view->setScriptPath(APPLICATION_PATH . '/modules/journal/views/scripts/');

        return $view;
    }

    private function ensureDefaultRoutes(): void
    {
        $router = Zend_Controller_Front::getInstance()->getRouter();
        if (!$router->hasRoute('default')) {
            $router->addDefaultRoutes();
        }
    }

    /**
     * @return list<string>
     */
    private function flashMessages(string $namespace): array
    {
        /** @var \Zend_Controller_Action_Helper_FlashMessenger $messenger */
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
        foreach ([PaperController::ERROR, PaperController::WARNING, PaperController::SUCCESS, 'error'] as $namespace) {
            $this->flashMessages($namespace);
        }
    }
}
