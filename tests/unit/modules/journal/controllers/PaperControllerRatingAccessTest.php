<?php

declare(strict_types=1);

namespace unit\modules\journal\controllers;

use Ccsd_User_Models_UserMapper;
use DOMDocument;
use DOMElement;
use Episciences\Security\AccessLog;
use Episciences_Acl;
use Episciences_CommentsManager;
use Episciences_Paper;
use Episciences_Paper_Logger;
use Episciences_Rating_Criterion;
use Episciences_Rating_Grid;
use Episciences_Rating_Report;
use Episciences_Review;
use Episciences_User_Assignment;
use Episciences_User_Invitation;
use Episciences_User_AssignmentsManager;
use PaperController;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionProperty;
use RuntimeException;
use unit\library\Episciences\Security\SecurityLogCaptureTrait;
use unit\modules\ControllerTestCase;
use unit\modules\support\DispatchResult;
use unit\modules\support\RecordingDbAdapter;
use Zend_Controller_Action_HelperBroker;
use Zend_Controller_Front;
use Zend_Controller_Request_HttpTestCase;
use Zend_Controller_Response_HttpTestCase;
use Zend_Db_Table_Abstract;
use Zend_Form;
use Zend_Locale;
use Zend_Registry;
use Zend_Session_Namespace;

require_once APPLICATION_PATH . '/modules/journal/controllers/PaperController.php';

/**
 * Rating page of a paper (PaperController::ratingAction()): who may rate the paper, and on behalf of whom.
 */
final class PaperControllerRatingAccessTest extends ControllerTestCase
{
    use SecurityLogCaptureTrait;

    private const int DOCID = 1234;
    private const int OWNER_UID = 1111;
    private const int REVIEWER_UID = 7777;
    private const int OTHER_UID = 8888;
    private const string MAIL_DOMAIN = '@rating-report.example.org';

    /** @var list<string>|null mails waiting to be sent before the test, null when it sends none */
    private ?array $unsentMailsBefore = null;

    /** @var array<int, string> assignment status of the reviewers of the paper, by uid */
    private array $reviewers = [];

    /** @var list<int> */
    private array $coAuthors = [];

    /** @var list<int> */
    private array $editors = [];

    /** status of the paper read on its locked row, null for the stored status */
    private ?int $lockedStatus = null;

    /** permanent id of the paper: another docid for a new version */
    private int $paperId = self::DOCID;

    /** @var array<int, int> aliases saved before the request, by docid */
    private array $storedAliases = [];

    protected function setUp(): void
    {
        Episciences_CommentsManager::getCachePool()->clear();
        Episciences_User_AssignmentsManager::getCachePool()->clear();
        $router = Zend_Controller_Front::getInstance()->getRouter();
        if (!$router->hasRoute('default')) {
            $router->addDefaultRoutes();
        }
        $this->clearFlashMessages();
        RatingTestReport::reset();
        RatingTestController::reset();
        // a session token exists, as on any page displaying the rating form
        $this->requestToken();
    }

    protected function tearDown(): void
    {
        $_FILES = [];
        $this->removeMailsOfTheTest();
        self::accountCache([]);
        $this->clearFlashMessages();
        Episciences_User_AssignmentsManager::getCachePool()->clear();
        RatingTestReport::reset();
        RatingTestController::reset();
    }

    // ------------------------------------------------------------------
    // Paper lookup
    // ------------------------------------------------------------------

    public function testPaperOfAnotherJournalIsAnsweredAsUnknown(): void
    {
        $this->givenRatingPage(rvid: RVID + 1);
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_SECRETARY]);

        $result = $this->rate(['id' => (string)self::DOCID, 'reviewer_uid' => (string)self::REVIEWER_UID]);

        self::assertSame('/paper/ratings', $result->redirectUrl());
        self::assertSame([[AccessLog::NOT_FOUND_MASKED, 'paper_not_in_journal']], $this->loggedEvents());
        $this->assertNothingWritten();
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function invalidIds(): iterable
    {
        yield 'zero' => ['0'];
        yield 'negative' => ['-3'];
        yield 'not a number' => ['abc'];
        yield 'array' => [[(string)self::DOCID]];
    }

    #[DataProvider('invalidIds')]
    public function testInvalidPaperIdIsAnsweredAsUnknown(mixed $id): void
    {
        $this->givenRatingPage();
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_SECRETARY]);

        $result = $this->rate(['id' => $id]);

        self::assertSame('/paper/ratings', $result->redirectUrl());
        self::assertSame([[AccessLog::NOT_FOUND_MASKED, 'paper_not_in_journal']], $this->loggedEvents());
        $this->assertNothingWritten();
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function invalidReviewerIds(): iterable
    {
        yield 'zero' => ['0'];
        yield 'negative' => ['-1'];
        yield 'array' => [[(string)self::REVIEWER_UID]];
    }

    #[DataProvider('invalidReviewerIds')]
    public function testInvalidReviewerIdIsRefused(mixed $reviewerUid): void
    {
        $this->givenRatingPage();
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_SECRETARY]);

        $result = $this->rate(['id' => (string)self::DOCID, 'reviewer_uid' => $reviewerUid]);

        self::assertNotNull($result->redirectUrl());
        self::assertSame([[AccessLog::NOT_FOUND_MASKED, 'reviewer_not_found']], $this->loggedEvents());
        $this->assertNothingWritten();
    }

    // ------------------------------------------------------------------
    // Who may rate, on behalf of whom
    // ------------------------------------------------------------------

    public function testReviewerOfThePaperRatesOnlyAsThemselves(): void
    {
        $this->givenRatingPage();
        $this->reviewers[self::OTHER_UID] = Episciences_User_Assignment::STATUS_ACTIVE;
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_REVIEWER], self::OTHER_UID);

        $result = $this->rate(['id' => (string)self::DOCID, 'reviewer_uid' => (string)self::REVIEWER_UID]);

        self::assertSame('/', $result->redirectUrl());
        self::assertSame([[AccessLog::ACCESS_REDIRECTED, 'editorial_role_required']], $this->loggedEvents());
        $this->assertNothingWritten();
    }

    public function testRatingWithoutReviewerGivenNeedsAReviewerOfThePaper(): void
    {
        $this->givenRatingPage();
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_REVIEWER], self::OTHER_UID);

        $result = $this->rate(['id' => (string)self::DOCID]);

        self::assertSame('/', $result->redirectUrl());
        self::assertSame([[AccessLog::ACCESS_REDIRECTED, 'assigned_reviewer_required']], $this->loggedEvents());
        $this->assertNothingWritten();
    }

    public function testUserWhoIsNotAReviewerOfThePaperDoesNotRateForAReviewer(): void
    {
        $this->givenRatingPage();
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_REVIEWER], self::OTHER_UID);

        $result = $this->rate(['id' => (string)self::DOCID, 'reviewer_uid' => (string)self::REVIEWER_UID]);

        self::assertSame('/', $result->redirectUrl());
        self::assertSame([[AccessLog::ACCESS_REDIRECTED, 'editorial_role_required']], $this->loggedEvents());
        $this->assertNothingWritten();
    }

    public function testGuestEditorNotAssignedToThePaperDoesNotRateForAReviewer(): void
    {
        $this->givenRatingPage();
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_GUEST_EDITOR], self::OTHER_UID);

        $result = $this->rate(['id' => (string)self::DOCID, 'reviewer_uid' => (string)self::REVIEWER_UID]);

        self::assertSame('/', $result->redirectUrl());
        self::assertSame([[AccessLog::ACCESS_REDIRECTED, 'editorial_role_required']], $this->loggedEvents());
        $this->assertNothingWritten();
    }

    public function testEditorNotAssignedToThePaperOfAnEncapsulatingJournalDoesNotRate(): void
    {
        $this->givenRatingPage([Episciences_Review::SETTING_ENCAPSULATE_EDITORS => '1']);
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_EDITOR]);

        $result = $this->rate(['id' => (string)self::DOCID, 'reviewer_uid' => (string)self::REVIEWER_UID]);

        self::assertSame('/', $result->redirectUrl());
        self::assertSame([[AccessLog::ACCESS_REDIRECTED, 'paper_permissions']], $this->loggedEvents());
        $this->assertNothingWritten();
    }

    public function testSecretaryWithAConflictOfInterestDoesNotRate(): void
    {
        // with the conflicts of interest enabled, an editorial member who did not declare having none is not cleared
        $this->givenRatingPage([Episciences_Review::SETTING_SYSTEM_IS_COI_ENABLED => '1']);
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_SECRETARY]);

        $result = $this->rate(['id' => (string)self::DOCID, 'reviewer_uid' => (string)self::UID]);

        self::assertSame('/', $result->redirectUrl());
        self::assertSame([[AccessLog::ACCESS_REDIRECTED, 'conflict_of_interest']], $this->loggedEvents());
        $this->assertNothingWritten();
    }

    public function testAuthorDoesNotRateTheirPaper(): void
    {
        $this->givenRatingPage();
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_SECRETARY], self::OWNER_UID);

        $result = $this->rate(['id' => (string)self::DOCID, 'reviewer_uid' => (string)self::OWNER_UID]);

        self::assertSame('/administratepaper/list', $result->redirectUrl());
        self::assertSame([[AccessLog::ACCESS_REDIRECTED, 'author_or_co_author']], $this->loggedEvents());
        $this->assertNothingWritten();
    }

    public function testCoAuthorWhoIsAReviewerDoesNotRateThePaper(): void
    {
        $this->givenRatingPage();
        $this->reviewers[self::OTHER_UID] = Episciences_User_Assignment::STATUS_ACTIVE;
        $this->coAuthors[] = self::OTHER_UID;
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_REVIEWER], self::OTHER_UID);

        $result = $this->rate(['id' => (string)self::DOCID]);

        self::assertSame('/paper/ratings', $result->redirectUrl());
        self::assertSame([[AccessLog::ACCESS_REDIRECTED, 'author_or_co_author']], $this->loggedEvents());
        $this->assertNothingWritten();
    }

    public function testRatingIsNotWrittenForAReviewerWhoIsACoAuthor(): void
    {
        $this->givenRatingPage();
        $this->coAuthors[] = self::REVIEWER_UID;
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_SECRETARY]);

        $result = $this->rate(['id' => (string)self::DOCID, 'reviewer_uid' => (string)self::REVIEWER_UID]);

        self::assertSame('/administratepaper/list', $result->redirectUrl());
        self::assertSame([[AccessLog::ACCESS_REDIRECTED, 'target_reviewer_is_author_or_co_author']], $this->loggedEvents());
        $this->assertNothingWritten();
    }

    public function testSecretaryDoesNotRateForAUserWhoIsNotAReviewerOfThePaper(): void
    {
        $this->givenRatingPage();
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_SECRETARY]);

        $result = $this->rate(['id' => (string)self::DOCID, 'reviewer_uid' => (string)self::OTHER_UID]);

        self::assertSame('/', $result->redirectUrl());
        self::assertSame([[AccessLog::ACCESS_REDIRECTED, 'target_reviewer_not_assigned']], $this->loggedEvents());
        $this->assertNothingWritten();
    }

    // ------------------------------------------------------------------
    // Opening the page writes nothing; the first save creates the review
    // ------------------------------------------------------------------

    public function testOpeningTheGridForOneselfWritesNothing(): void
    {
        $this->givenRatingPage();
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_SECRETARY]);

        $result = $this->rate(['id' => (string)self::DOCID, 'reviewer_uid' => (string)self::UID]);

        self::assertNull($result->redirectUrl());
        self::assertInstanceOf(Zend_Form::class, $result->view?->rating_form);
        self::assertSame([], $this->loggedEvents());
        $this->assertNothingWritten();
        self::assertSame([], $this->db->transactions());
    }

    public function testOpeningTheGridOfAReviewerWritesNothing(): void
    {
        $this->givenRatingPage();
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_SECRETARY]);

        $result = $this->rate(['id' => (string)self::DOCID, 'reviewer_uid' => (string)self::REVIEWER_UID]);

        self::assertNull($result->redirectUrl());
        $view = $result->view;
        self::assertNotNull($view);
        self::assertInstanceOf(Zend_Form::class, $view->rating_form);
        self::assertTrue($view->onbehalf);
        $this->assertNothingWritten();
    }

    public function testFirstSaveMakesTheEditorialMemberAReviewerOnce(): void
    {
        $this->givenRatingPage();
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_SECRETARY]);

        $result = $this->rate(['id' => (string)self::DOCID, 'reviewer_uid' => (string)self::UID], $this->draft());

        self::assertSame('/administratepaper/view?id=' . self::DOCID, $result->redirectUrl());
        self::assertSame(1, $this->reviewerAssignmentsInserted(self::UID));
        self::assertSame(1, $this->insertsInto(T_ALIAS));
        self::assertSame(1, $this->statusLogs(Episciences_Paper::STATUS_OK_FOR_REVIEWING));
        self::assertSame(1, RatingTestReport::$saved);
        self::assertSame(['begin', 'commit'], $this->db->transactions());
    }

    public function testFirstSaveOnAReviewedPaperPutsItBackUnderReview(): void
    {
        $this->givenRatingPage();
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_SECRETARY]);
        // the reviews already received were all completed
        $this->lockedStatus = Episciences_Paper::STATUS_REVIEWED;

        $this->rate(['id' => (string)self::DOCID, 'reviewer_uid' => (string)self::UID], $this->draft());

        self::assertSame(1, $this->reviewerAssignmentsInserted(self::UID));
        self::assertSame(1, $this->statusLogs(Episciences_Paper::STATUS_BEING_REVIEWED));
        self::assertSame(0, $this->statusLogs(Episciences_Paper::STATUS_OK_FOR_REVIEWING));
    }

    public function testFirstSaveOnANewVersionKeepsTheAliasOfTheReviewer(): void
    {
        $this->givenRatingPage();
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_SECRETARY]);
        // reviewer 5 of the first version
        $this->paperId = self::DOCID - 1;
        $this->storedAliases = [self::DOCID - 1 => 5];

        $this->rate(['id' => (string)self::DOCID, 'reviewer_uid' => (string)self::UID], $this->draft());

        $aliases = array_values(array_filter($this->db->inserts(), static fn(array $insert): bool => $insert['table'] === T_ALIAS));
        self::assertCount(1, $aliases);
        self::assertSame(self::DOCID, (int)$aliases[0]['values']['DOCID']);
        self::assertSame(5, (int)$aliases[0]['values']['ALIAS']);
    }

    public function testReportNotSavedYetIsBuiltFromTheGridOfThePaper(): void
    {
        $directory = dirname(__DIR__, 5) . '/build/rating-grid-' . bin2hex(random_bytes(6)) . '/';
        $grid = new Episciences_Rating_Grid(['filename' => 'grid_0.xml']);
        $grid->setCriteria([new Episciences_Rating_Criterion([
            'visibility' => 'editors',
            'type' => Episciences_Rating_Criterion::TYPE_CRITERION,
            'labels' => ['en' => 'Sound methodology'],
            'comment_setting' => 1,
        ])]);
        self::assertTrue($grid->save($directory));
        $paper = $this->createMock(Episciences_Paper::class);
        $paper->method('getGridPath')->willReturn($directory . 'grid_0.xml');
        $paper->method('getDocid')->willReturn(self::DOCID);

        try {
            $report = (new RatingGridController(new Zend_Controller_Request_HttpTestCase(), new Zend_Controller_Response_HttpTestCase()))
                ->reportFromGrid($paper, self::REVIEWER_UID);
        } finally {
            @unlink($directory . 'grid_0.xml');
            @rmdir($directory);
        }

        self::assertInstanceOf(Episciences_Rating_Report::class, $report);
        self::assertSame(self::DOCID, (int)$report->getDocid());
        self::assertSame(self::REVIEWER_UID, (int)$report->getUid());
        self::assertCount(1, $report->getCriteria());
        self::assertSame(['en' => 'Sound methodology'], $report->getCriteria()[0]->getLabels());
        self::assertEmpty($report->getCreation_date(), 'the report is not saved');
        self::assertSame([], $this->db->inserts());
    }

    public function testPaperWithoutGridHasNoReport(): void
    {
        $paper = $this->createMock(Episciences_Paper::class);
        $paper->method('getGridPath')->willReturn(false);

        $controller = new RatingGridController(new Zend_Controller_Request_HttpTestCase(), new Zend_Controller_Response_HttpTestCase());

        self::assertNull($controller->reportFromGrid($paper, self::REVIEWER_UID));
    }

    public function testSavingTwiceDoesNotDuplicateTheReview(): void
    {
        $this->givenRatingPage();
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_SECRETARY]);

        // the second save is sent from the same page; the report of the first one is not read back
        RatingTestReport::$keepSaved = false;
        $this->rate(['id' => (string)self::DOCID, 'reviewer_uid' => (string)self::UID], $this->draft());
        Episciences_User_AssignmentsManager::getCachePool()->clear();
        $this->rate(['id' => (string)self::DOCID, 'reviewer_uid' => (string)self::UID], $this->draft());

        self::assertSame(1, $this->reviewerAssignmentsInserted(self::UID));
        self::assertSame(1, $this->insertsInto(T_ALIAS));
        self::assertSame(1, $this->statusLogs(Episciences_Paper::STATUS_OK_FOR_REVIEWING));
        self::assertSame(2, RatingTestReport::$saved);

        // the rating is then validated: a draft sent later does not reopen it
        RatingTestReport::store(self::UID, Episciences_Rating_Report::STATUS_COMPLETED);
        $this->rate(['id' => (string)self::DOCID, 'reviewer_uid' => (string)self::UID], $this->draft());

        self::assertSame(2, RatingTestReport::$saved);
        self::assertSame(Episciences_Rating_Report::STATUS_COMPLETED, RatingTestReport::stored(self::UID)?->getStatus());
    }

    public function testSavingForAnAssignedReviewerKeepsTheirAssignment(): void
    {
        $this->givenRatingPage();
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_SECRETARY]);

        $result = $this->rate(['id' => (string)self::DOCID, 'reviewer_uid' => (string)self::REVIEWER_UID], $this->draft());

        self::assertSame('/administratepaper/view?id=' . self::DOCID, $result->redirectUrl());
        self::assertSame(0, $this->reviewerAssignmentsInserted(self::REVIEWER_UID));
        self::assertSame(0, $this->reviewerAssignmentsInserted(self::UID));
        self::assertSame(0, $this->statusLogs(Episciences_Paper::STATUS_OK_FOR_REVIEWING));
        self::assertSame(1, RatingTestReport::$saved);
    }


    // ------------------------------------------------------------------
    // Saves sent at the same time, failures, order of the writes
    // ------------------------------------------------------------------

    public function testRatingCompletedMeanwhileIsNotSavedAgain(): void
    {
        $this->givenRatingPage();
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_SECRETARY]);
        RatingTestController::$storedOnlyUnderLock = true;
        RatingTestReport::store(self::UID, Episciences_Rating_Report::STATUS_COMPLETED);

        $result = $this->rate(['id' => (string)self::DOCID, 'reviewer_uid' => (string)self::UID], $this->draft());

        self::assertSame('/administratepaper/view/id/' . self::DOCID . '/is_completed/true', $result->redirectUrl());
        self::assertSame(['begin', 'rollback'], $this->db->transactions());
        $this->assertNothingWritten();
        self::assertSame(Episciences_Rating_Report::STATUS_COMPLETED, RatingTestReport::stored(self::UID)?->getStatus());
    }

    public function testDraftSavedMeanwhileIsUpdatedWithoutAddingTheReviewerAgain(): void
    {
        $this->givenRatingPage();
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_SECRETARY]);
        RatingTestController::$storedOnlyUnderLock = true;
        RatingTestReport::store(self::UID, Episciences_Rating_Report::STATUS_WIP);

        $result = $this->rate(['id' => (string)self::DOCID, 'reviewer_uid' => (string)self::UID], $this->draft());

        self::assertSame('/administratepaper/view?id=' . self::DOCID, $result->redirectUrl());
        self::assertSame(['begin', 'commit'], $this->db->transactions());
        self::assertSame(0, $this->reviewerAssignmentsInserted(self::UID));
        self::assertSame(0, $this->insertsInto(T_ALIAS));
        self::assertSame(0, $this->statusLogs(Episciences_Paper::STATUS_OK_FOR_REVIEWING));
        self::assertSame(1, RatingTestReport::$saved);
        self::assertSame(1, $this->reportLogs());
    }

    public function testGridPostWithoutRequestTokenWritesNothing(): void
    {
        $this->givenRatingPage();
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_SECRETARY]);

        $result = $this->rate(['id' => (string)self::DOCID, 'reviewer_uid' => (string)self::UID], $this->draft(), false);

        self::assertNull($result->redirectUrl());
        self::assertSame([PaperController::EXPIRED_TOKEN_RATING_MESSAGE], $this->flashMessages(PaperController::ERROR));
        self::assertSame([], $this->db->transactions());
        $this->assertNothingWritten();
    }

    public function testInvalidGridIsNotSaved(): void
    {
        $this->givenRatingPage();
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_SECRETARY]);
        RatingTestController::$withNoteCriterion = true;

        $result = $this->rate(
            ['id' => (string)self::DOCID, 'reviewer_uid' => (string)self::UID],
            ['submitRatingForm' => '1', 'note_item_1' => '7']
        );

        self::assertNull($result->redirectUrl());
        self::assertSame(['Ce formulaire comporte des erreurs.'], $this->flashMessages(PaperController::ERROR));
        self::assertSame([], $this->db->transactions());
        $this->assertNothingWritten();
    }

    public function testFailedSaveIsRolledBackWithoutNotification(): void
    {
        $this->givenRatingPage();
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_SECRETARY]);
        RatingTestReport::$saveResult = false;

        $result = $this->rate(['id' => (string)self::DOCID, 'reviewer_uid' => (string)self::UID], $this->draft());

        self::assertSame('/administratepaper/view?id=' . self::DOCID, $result->redirectUrl());
        self::assertSame(['begin', 'rollback'], $this->db->transactions());
        self::assertSame(0, $this->reportLogs());
        self::assertSame(["Votre évaluation n'a pas pu être enregistrée."], $this->flashMessages(PaperController::ERROR));
    }

    public function testSaveErrorIsRolledBackAndRaised(): void
    {
        $this->givenRatingPage();
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_SECRETARY]);
        RatingTestReport::$saveError = true;

        try {
            $this->rate(['id' => (string)self::DOCID, 'reviewer_uid' => (string)self::UID], $this->draft());
            self::fail('the save error is raised');
        } catch (RuntimeException $e) {
            self::assertSame('report not written', $e->getMessage());
        }

        self::assertSame(['begin', 'rollback'], $this->db->transactions());
        self::assertSame(0, $this->reportLogs());
    }

    public function testRatingIsLoggedAfterTheCommit(): void
    {
        $this->givenRatingPage();
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_SECRETARY]);

        $this->rate(['id' => (string)self::DOCID, 'reviewer_uid' => (string)self::UID], $this->draft());

        $journal = $this->db->journal();
        $reportLog = array_key_first(array_filter($this->db->inserts(), fn(array $insert): bool => $this->isReportLog($insert)));
        self::assertNotNull($reportLog);
        $commit = array_search('commit', $journal, true);
        $logged = array_search('insert:' . $reportLog, $journal, true);
        self::assertIsInt($commit);
        self::assertIsInt($logged);
        self::assertGreaterThan($commit, $logged);
    }

    public function testPaperStatusIsReadOnItsLockedRow(): void
    {
        $this->givenRatingPage();
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_SECRETARY]);
        // another save moved the paper forward after this page was opened
        $this->lockedStatus = Episciences_Paper::STATUS_BEING_REVIEWED;

        $this->rate(['id' => (string)self::DOCID, 'reviewer_uid' => (string)self::UID], $this->draft());

        $journal = $this->db->journal();
        $lock = null;
        foreach ($this->db->queries() as $index => $query) {
            if (str_contains($query['sql'], 'FROM `' . T_PAPERS . '`') && str_ends_with(rtrim($query['sql']), 'FOR UPDATE')) {
                $lock = array_search('query:' . $index, $journal, true);
            }
        }
        self::assertIsInt($lock, 'the paper row is locked');
        self::assertGreaterThan(array_search('begin', $journal, true), $lock);
        self::assertLessThan(array_search('commit', $journal, true), $lock);
        self::assertSame(1, $this->reviewerAssignmentsInserted(self::UID));
        self::assertSame(0, $this->statusLogs(Episciences_Paper::STATUS_OK_FOR_REVIEWING));
    }

    public function testSavedReportIsUpdatedWithoutTransaction(): void
    {
        $this->givenRatingPage();
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_SECRETARY]);
        RatingTestReport::store(self::UID, Episciences_Rating_Report::STATUS_WIP);

        $this->rate(['id' => (string)self::DOCID, 'reviewer_uid' => (string)self::UID], $this->draft());

        self::assertSame([], $this->db->transactions());
        self::assertSame(1, RatingTestReport::$saved);
        self::assertSame(0, $this->reviewerAssignmentsInserted(self::UID));
    }

    // ------------------------------------------------------------------
    // Comments sent from the rating page
    // ------------------------------------------------------------------

    public function testCommentWithoutRequestTokenStaysOnTheSameRatingPage(): void
    {
        $this->givenRatingPage([Episciences_Review::SETTING_REVIEWERS_CAN_COMMENT_ARTICLES => '1']);
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_SECRETARY]);

        $result = $this->rate(
            ['id' => (string)self::DOCID, 'reviewer_uid' => (string)self::UID],
            ['postComment' => '1', 'comment' => 'Question'],
            false
        );

        self::assertSame('/paper/rating?id=' . self::DOCID . '&reviewer_uid=' . self::UID, $result->redirectUrl());
        self::assertSame([PaperController::EXPIRED_TOKEN_COMMENT_MESSAGE], $this->flashMessages(PaperController::ERROR));
        $this->assertNothingWritten();
    }

    public function testEmptyCommentIsNotSent(): void
    {
        $this->givenRatingPage([Episciences_Review::SETTING_REVIEWERS_CAN_COMMENT_ARTICLES => '1']);
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_SECRETARY]);

        $result = $this->rate(
            ['id' => (string)self::DOCID, 'reviewer_uid' => (string)self::UID],
            ['postComment' => '1', 'comment' => '']
        );

        self::assertSame('/paper/rating?id=' . self::DOCID . '&reviewer_uid=' . self::UID, $result->redirectUrl());
        self::assertSame(["Votre commentaire n'a pas pu être envoyé."], $this->flashMessages(PaperController::ERROR));
        $this->assertNothingWritten();
    }

    // ------------------------------------------------------------------
    // Other access rules
    // ------------------------------------------------------------------

    public function testRatingForOneselfWithAPendingInvitationLeadsToTheInvitation(): void
    {
        $this->givenRatingPage();
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_SECRETARY]);
        RatingTestController::$invitations = [self::UID => [['INVITATION_ID' => 55, 'DOCID' => self::DOCID]]];
        $this->db->respondTo('/FROM `' . preg_quote(T_USER_INVITATIONS, '/') . '`/', [[
            'ID' => 55,
            'AID' => 1,
            'STATUS' => Episciences_User_Invitation::STATUS_PENDING,
            'SENDING_DATE' => '2026-01-01 00:00:00',
            'SENDER_UID' => self::OWNER_UID,
            'EXPIRATION_DATE' => '2999-12-31 00:00:00',
        ]]);

        $result = $this->rate(['id' => (string)self::DOCID, 'reviewer_uid' => (string)self::UID]);

        self::assertSame('/reviewer/invitation/id/55', $result->redirectUrl());
        self::assertSame([[AccessLog::ACCESS_REDIRECTED, 'pending_invitation']], $this->loggedEvents());
        $this->assertNothingWritten();
    }

    public function testRatingForOneselfLeadsToTheLastInvitation(): void
    {
        $this->givenRatingPage();
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_SECRETARY]);
        // An earlier invitation, answered or expired, comes first
        RatingTestController::$invitations = [self::UID => [
            ['INVITATION_ID' => 54, 'DOCID' => self::DOCID],
            ['INVITATION_ID' => 55, 'DOCID' => self::DOCID],
        ]];
        $this->db->respondTo('/FROM `' . preg_quote(T_USER_INVITATIONS, '/') . '`/', [[
            'ID' => 55,
            'AID' => 1,
            'STATUS' => Episciences_User_Invitation::STATUS_PENDING,
            'SENDING_DATE' => '2026-01-01 00:00:00',
            'SENDER_UID' => self::OWNER_UID,
            'EXPIRATION_DATE' => '2999-12-31 00:00:00',
        ]]);

        $result = $this->rate(['id' => (string)self::DOCID, 'reviewer_uid' => (string)self::UID]);

        self::assertSame('/reviewer/invitation/id/55', $result->redirectUrl());
        $this->assertNothingWritten();
    }

    public function testRatingIsNotWrittenForTheAuthor(): void
    {
        $this->givenRatingPage();
        $this->reviewers[self::OWNER_UID] = Episciences_User_Assignment::STATUS_ACTIVE;
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_SECRETARY]);

        $result = $this->rate(['id' => (string)self::DOCID, 'reviewer_uid' => (string)self::OWNER_UID]);

        self::assertSame('/administratepaper/list', $result->redirectUrl());
        self::assertSame([[AccessLog::ACCESS_REDIRECTED, 'target_reviewer_is_author_or_co_author']], $this->loggedEvents());
        $this->assertNothingWritten();
    }

    public function testAssignedReviewerOpensTheirGridWithoutWriting(): void
    {
        $this->givenRatingPage();
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_REVIEWER], self::REVIEWER_UID);
        RatingTestReport::store(self::REVIEWER_UID, Episciences_Rating_Report::STATUS_PENDING);

        $result = $this->rate(['id' => (string)self::DOCID]);

        self::assertNull($result->redirectUrl());
        self::assertInstanceOf(Zend_Form::class, $result->view?->rating_form);
        self::assertSame([], $this->loggedEvents());
        $this->assertNothingWritten();
    }

    public function testGuestEditorOfThePaperOpensTheGridOfAReviewer(): void
    {
        $this->givenRatingPage();
        $this->editors[] = self::UID;
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_GUEST_EDITOR]);

        $result = $this->rate(['id' => (string)self::DOCID, 'reviewer_uid' => (string)self::REVIEWER_UID]);

        self::assertNull($result->redirectUrl());
        self::assertInstanceOf(Zend_Form::class, $result->view?->rating_form);
        self::assertSame([], $this->loggedEvents());
        $this->assertNothingWritten();
    }

    public function testAttachmentRemovalLeadsBackToTheGridOfTheSameReviewer(): void
    {
        $this->givenRatingPage();
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_SECRETARY]);
        RatingTestReport::store(self::REVIEWER_UID, Episciences_Rating_Report::STATUS_WIP);

        $request = $this->postRequest([], true, [
            'docid' => (string)self::DOCID,
            'uid' => (string)self::REVIEWER_UID,
            'cid' => 'item_0',
            'file' => 'report.pdf',
        ]);
        $result = $this->dispatch(RatingTestController::class, 'deleteattachmentreport', $request);

        self::assertSame('/paper/rating?id=' . self::DOCID . '&reviewer_uid=' . self::REVIEWER_UID, $result->redirectUrl());
        $this->assertNothingWritten();
    }

    public function testAttachmentOfAnotherReviewerLeadsBackToTheOwnGrid(): void
    {
        $this->givenRatingPage();
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_REVIEWER], self::OTHER_UID);
        RatingTestReport::store(self::REVIEWER_UID, Episciences_Rating_Report::STATUS_WIP);

        $request = $this->postRequest([], true, [
            'docid' => (string)self::DOCID,
            'uid' => (string)self::REVIEWER_UID,
            'cid' => 'item_0',
            'file' => 'report.pdf',
        ]);
        $result = $this->dispatch(RatingTestController::class, 'deleteattachmentreport', $request);

        self::assertSame('/paper/rating?id=' . self::DOCID, $result->redirectUrl());
        $this->assertNothingWritten();
    }

    // ------------------------------------------------------------------
    // File and comment of the reviewer
    // ------------------------------------------------------------------

    public function testFileNameOfTheReportIsNotReadFromThePostedFields(): void
    {
        $this->givenFileFieldLeftEmpty();
        $this->givenRatingPage();
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_REVIEWER], self::REVIEWER_UID);
        RatingTestReport::store(self::REVIEWER_UID, Episciences_Rating_Report::STATUS_PENDING, true);

        $this->rate(['id' => (string)self::DOCID], $this->draft() + ['file_item_0' => ['name' => 'posted-name.pdf']]);

        self::assertSame(1, RatingTestReport::$saved);
        self::assertSame([], RatingTestReport::stored(self::REVIEWER_UID)?->getAttachments());
    }

    public function testEditorsReadTheTextOfTheReviewerAsWritten(): void
    {
        $markup = '<a href="https://reviewer.example.org">Open</a>';
        $this->givenFileFieldLeftEmpty();
        $this->givenRatingPage();
        $this->givenMailsToTheEditor();
        $reviewer = $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_REVIEWER], self::REVIEWER_UID);
        $reviewer->setLangueid('en');
        $reviewer->setEmail('reviewer' . self::MAIL_DOMAIN);
        // a report saved earlier, whose file name holds markup
        RatingTestReport::store(self::REVIEWER_UID, Episciences_Rating_Report::STATUS_WIP, true);
        foreach (RatingTestReport::stored(self::REVIEWER_UID)?->getCriteria() ?? [] as $criterion) {
            $criterion->setAttachment('">' . $markup);
        }

        $this->rate(['id' => (string)self::DOCID], [
            'validateRating' => '1',
            // the editor of the page sends the typed text encoded, here twice
            'comment_item_0' => '<p><strong>Fine</strong> ' . htmlspecialchars(htmlspecialchars($markup)) . '</p>',
        ]);

        $report = $this->reportMail();
        self::assertStringContainsString($markup, $report->textContent);
        self::assertSame('Fine', $report->getElementsByTagName('strong')->item(1)?->textContent);
        $links = [];
        foreach ($report->getElementsByTagName('a') as $link) {
            $links[] = $link->getAttribute('href');
        }
        self::assertNotContains('https://reviewer.example.org', $links);
        self::assertContains(rtrim(APPLICATION_URL, '/') . '/' . self::DOCID . '/report//">' . $markup, $links);
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    /**
     * The criterion accepts a file; the browser sends its field without file
     */
    private function givenFileFieldLeftEmpty(): void
    {
        RatingTestController::$withAttachment = true;
        $_FILES = ['file_item_0' => ['name' => '', 'type' => '', 'tmp_name' => '', 'error' => UPLOAD_ERR_NO_FILE, 'size' => 0]];
    }

    /**
     * One editor to notify, and the default mail templates
     */
    private function givenMailsToTheEditor(): void
    {
        $this->editors = [self::OTHER_UID];
        $this->unsentMailsBefore = self::unsentMails();
        // Existing folder: none is created for the files of the mail, the test sends none
        $session = new Zend_Session_Namespace(SESSION_NAMESPACE);
        $session->currentAttachmentsPath = sys_get_temp_dir() . '/';
        // The account is only found in the account cache, never in a real CAS database
        self::accountCache([self::OTHER_UID => [
            'UID' => self::OTHER_UID,
            'USERNAME' => 'editor',
            'EMAIL' => 'editor' . self::MAIL_DOMAIN,
            'CIV' => '',
            'FIRSTNAME' => 'Ada',
            'MIDDLENAME' => '',
            'LASTNAME' => 'Lovelace',
            'TIME_REGISTERED' => '2026-01-01 00:00:00',
            'TIME_MODIFIED' => '2026-01-01 00:00:00',
            'VALID' => 1,
        ]]);
        Zend_Registry::set('languages', ['en', 'fr']);
        Zend_Registry::set('Zend_Locale', new Zend_Locale('en_US'));
        $this->db->respondTo('/FROM `' . T_MAIL_TEMPLATES . '`/', static fn(string $sql): array => preg_match("/`KEY` = '(paper_\\w+)'/", $sql, $matches) === 1
            ? [['ID' => 1, 'PARENTID' => null, 'RVID' => null, 'RVCODE' => null, 'KEY' => $matches[1], 'TYPE' => 'paper']]
            : []);
    }

    /**
     * @param array<int, array<string, mixed>> $accounts accounts of the CAS database, by UID
     */
    private static function accountCache(array $accounts): void
    {
        (new ReflectionProperty(Ccsd_User_Models_UserMapper::class, '_cache'))->setValue(null, $accounts);
    }

    /**
     * @return list<string> folders of the mails waiting to be sent
     */
    private static function unsentMails(): array
    {
        $spool = EPISCIENCES_MAIL_PATH . 'unsent/';

        return is_dir($spool) ? array_values(array_diff(scandir($spool) ?: [], ['.', '..'])) : [];
    }

    /**
     * The mails written by the test are removed from the spool, other mails stay where they are
     */
    private function removeMailsOfTheTest(): void
    {
        $spool = EPISCIENCES_MAIL_PATH . 'unsent/';
        foreach (array_diff(self::unsentMails(), $this->unsentMailsBefore ?? self::unsentMails()) as $folder) {
            $mailFile = $spool . $folder . '/mail.xml';
            if (is_file($mailFile) && str_contains((string)file_get_contents($mailFile), self::MAIL_DOMAIN)) {
                unlink($mailFile);
                rmdir($spool . $folder);
            }
        }
    }

    /**
     * Mail with the report, decoded as Episciences_Mail_Sender::send() does
     */
    private function reportMail(): DOMElement
    {
        foreach ($this->db->inserts() as $insert) {
            $body = (string)($insert['values']['CONTENT'] ?? '');
            if ($insert['table'] === T_MAIL_LOG && str_contains($body, 'Here is the review')) {
                $dom = new DOMDocument();
                $dom->loadHTML('<?xml encoding="UTF-8"><body>' . htmlspecialchars_decode($body) . '</body>', LIBXML_NOERROR);
                self::assertInstanceOf(DOMElement::class, $dom->documentElement);

                return $dom->documentElement;
            }
        }
        self::fail('no mail with the report');
    }

    /**
     * @param array<string, mixed> $settings
     */
    private function givenRatingPage(array $settings = [], int $rvid = RVID): void
    {
        $this->givenJournal($settings + [
            Episciences_Review::SETTING_REVIEWERS_CAN_COMMENT_ARTICLES => '0',
            Episciences_Review::SETTING_REPOSITORIES => '[1]',
        ]);
        $this->reviewers = [self::REVIEWER_UID => Episciences_User_Assignment::STATUS_ACTIVE];
        $this->coAuthors = [];

        $this->editors = [];
        $this->lockedStatus = null;
        $this->paperId = self::DOCID;
        $this->storedAliases = [];

        $this->db->respondTo('/FROM `' . preg_quote(T_PAPERS, '/') . '`/', fn(string $sql): array => $this->paperRows($sql, $rvid));
        $this->db->respondTo('/FROM `' . preg_quote(T_ALIAS, '/') . '`/', fn(string $sql): array => $this->aliasRows($sql));
        $this->db->respondTo('/FROM `' . preg_quote(T_ASSIGNMENTS, '/') . '`/', fn(string $sql): array => $this->assignmentRows($sql));
        $this->db->respondTo('/FROM `' . preg_quote(T_USERS, '/') . '`/', static fn(string $sql): array => preg_match('/\bUID = (\d+)/', $sql, $match) === 1 ? [[
            'UID' => (int)$match[1],
            'uuid' => sprintf('00000000-0000-4000-8000-%012d', (int)$match[1]),
            'LANGUEID' => 'en',
            'SCREEN_NAME' => 'Ada Lovelace',
        ]] : []);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function paperRows(string $sql, int $rvid): array
    {
        if ($this->lockedStatus !== null && str_contains($sql, 'FOR UPDATE')) {
            return [['STATUS' => $this->lockedStatus]];
        }

        if (preg_match('/RVID = (\d+)/', $sql, $match) === 1 && (int)$match[1] !== $rvid) {
            return [];
        }

        if (str_contains($sql, 'DISTINCT')) {
            // Versions of the paper, the earliest first
            $versions = $this->paperId === self::DOCID ? [self::DOCID] : [$this->paperId, self::DOCID];
            $rows = [];
            foreach ($versions as $index => $docId) {
                $rows[] = ['DOCID' => $docId, 'VERSION' => $index + 1, 'WHEN' => '2026-01-0' . ($index + 1) . ' 00:00:00'];
            }

            return $rows;
        }

        return [[
            'DOCID' => self::DOCID,
            'PAPERID' => $this->paperId,
            'RVID' => $rvid,
            'VID' => 0,
            'SID' => 0,
            'UID' => self::OWNER_UID,
            'STATUS' => $this->currentPaperStatus(),
            'VERSION' => 1,
            'IDENTIFIER' => '42',
            'REPOID' => 1,
            'DOI' => '',
            'FLAG' => 'submitted',
            'WHEN' => '2026-01-01 00:00:00',
            'SUBMISSION_DATE' => '2026-01-01 00:00:00',
            'MODIFICATION_DATE' => '2026-01-01 00:00:00',
            'RECORD' => '<record><metadata><oai_dc:dc xmlns:oai_dc="http://www.openarchives.org/OAI/2.0/oai_dc/" xmlns:dc="http://purl.org/dc/elements/1.1/">'
                . '<dc:title>Paper title</dc:title><dc:creator>Lovelace, Ada</dc:creator></oai_dc:dc></metadata></record>',
        ]];
    }

    /**
     * Aliases inserted by the test, as the database would answer them
     *
     * @return list<array<string, mixed>>
     */
    private function aliasRows(string $sql): array
    {
        if (str_contains($sql, 'MAX(')) {
            return [['ALIAS' => count($this->db->inserts()) + 1]];
        }

        $rows = [];
        foreach ($this->storedAliases as $docId => $alias) {
            $rows[] = ['DOCID' => $docId, 'ALIAS' => $alias];
        }
        foreach ($this->db->inserts() as $insert) {
            if ($insert['table'] === T_ALIAS) {
                $rows[] = ['DOCID' => $insert['values']['DOCID'], 'ALIAS' => $insert['values']['ALIAS']];
            }
        }

        return $rows;
    }

    /**
     * Latest status saved by the test, as the database would answer it
     */
    private function currentPaperStatus(): int
    {
        $status = Episciences_Paper::STATUS_SUBMITTED;
        foreach ($this->db->updates() as $update) {
            if ($update['table'] === T_PAPERS && array_key_exists('STATUS', $update['values'])) {
                $status = (int)$update['values']['STATUS'];
            }
        }

        return $status;
    }

    /**
     * Reviewer and co-author assignments of the paper, with the reviewer assignments inserted by the test
     *
     * @return list<array<string, mixed>>
     */
    private function assignmentRows(string $sql): array
    {
        if (str_contains($sql, T_USER_INVITATIONS)) {
            return [];
        }

        $statuses = match (true) {
            str_contains($sql, "'" . Episciences_User_Assignment::ROLE_REVIEWER . "'") => $this->reviewerStatuses(),
            str_contains($sql, "'" . Episciences_Acl::ROLE_CO_AUTHOR . "'") => array_fill_keys($this->coAuthors, Episciences_User_Assignment::STATUS_ACTIVE),
            str_contains($sql, "'" . Episciences_Acl::ROLE_EDITOR . "'") => array_fill_keys($this->editors, Episciences_User_Assignment::STATUS_ACTIVE),
            default => [],
        };

        if (preg_match('/\bUID = (\d+)/', $sql, $match) === 1) {
            $statuses = array_intersect_key($statuses, [(int)$match[1] => true]);
        }

        $rows = [];
        foreach ($statuses as $uid => $status) {
            $rows[] = [
                'UID' => $uid,
                'ID' => $uid,
                'STATUS' => $status,
                'WHEN' => '2026-01-01 00:00:00',
                'RVID' => RVID,
                'ITEMID' => self::DOCID,
                'ITEM' => Episciences_User_Assignment::ITEM_PAPER,
                'TMP_USER' => 0,
                'ROLEID' => str_contains($sql, "'" . Episciences_Acl::ROLE_CO_AUTHOR . "'") ? Episciences_Acl::ROLE_CO_AUTHOR : Episciences_User_Assignment::ROLE_REVIEWER,
                'DEADLINE' => null,
            ];
        }

        return $rows;
    }

    /**
     * @return array<int, string>
     */
    private function reviewerStatuses(): array
    {
        $statuses = $this->reviewers;
        foreach ($this->db->inserts() as $insert) {
            if ($insert['table'] === T_ASSIGNMENTS && ($insert['values']['ROLEID'] ?? null) === Episciences_User_Assignment::ROLE_REVIEWER) {
                $statuses[(int)$insert['values']['UID']] = (string)$insert['values']['STATUS'];
            }
        }

        return $statuses;
    }

    /**
     * @param array<string, mixed> $query
     * @param array<string, mixed>|null $post posted fields, null for a GET request
     * @param bool $withRequestToken also post the session request token
     */
    private function rate(array $query, ?array $post = null, bool $withRequestToken = true): DispatchResult
    {
        $request = $post === null ? $this->getRequest() : $this->postRequest($post, $withRequestToken);
        $this->setQuery($request, $query);

        return $this->dispatch(RatingTestController::class, 'rating', $request);
    }

    /**
     * @param array<string, mixed> $query
     */
    private function setQuery(Zend_Controller_Request_HttpTestCase $request, array $query): void
    {
        $request->setQuery($query);
    }

    /**
     * @return array<string, string>
     */
    private function draft(): array
    {
        return ['submitRatingForm' => '1', 'comment_item_0' => 'Draft answer'];
    }

    private function assertNothingWritten(): void
    {
        self::assertSame([], $this->db->inserts(), 'nothing is inserted');
        self::assertSame([], $this->db->updates(), 'nothing is updated');
        self::assertSame([], $this->db->deletes(), 'nothing is deleted');
        self::assertSame(0, RatingTestReport::$saved, 'no rating report is saved');
    }

    private function reviewerAssignmentsInserted(int $uid): int
    {
        return count(array_filter(
            $this->db->inserts(),
            static fn(array $insert): bool => $insert['table'] === T_ASSIGNMENTS
                && ($insert['values']['ROLEID'] ?? null) === Episciences_User_Assignment::ROLE_REVIEWER
                && (int)($insert['values']['UID'] ?? 0) === $uid
        ));
    }

    private function insertsInto(string $table): int
    {
        return count(array_filter($this->db->inserts(), static fn(array $insert): bool => $insert['table'] === $table));
    }

    private function statusLogs(int $status): int
    {
        return count(array_filter(
            $this->db->inserts(),
            static fn(array $insert): bool => $insert['table'] === T_LOGS
                && ($insert['values']['ACTION'] ?? null) === Episciences_Paper_Logger::CODE_STATUS
                && str_contains((string)($insert['values']['DETAIL'] ?? ''), '"status":' . $status)
        ));
    }

    /**
     * Logs of a saved rating (sent after the save)
     */
    private function reportLogs(): int
    {
        return count(array_filter($this->db->inserts(), fn(array $insert): bool => $this->isReportLog($insert)));
    }

    /**
     * @param array{table: mixed, values: array<string, mixed>} $insert
     */
    private function isReportLog(array $insert): bool
    {
        return $insert['table'] === T_LOGS && in_array(
            $insert['values']['ACTION'] ?? null,
            [Episciences_Paper_Logger::CODE_REVIEWING_IN_PROGRESS, Episciences_Paper_Logger::CODE_REVIEWING_COMPLETED],
            true
        );
    }

    /**
     * @return list<string>
     */
    private function flashMessages(string $namespace): array
    {
        /** @var \Zend_Controller_Action_Helper_FlashMessenger $messenger */
        $messenger = Zend_Controller_Action_HelperBroker::getStaticHelper('FlashMessenger');
        /** @var list<string> $messages */
        $messages = array_values(array_merge($messenger->getMessages($namespace), $messenger->getCurrentMessages($namespace)));
        $messenger->clearMessages($namespace);
        $messenger->clearCurrentMessages($namespace);

        return $messages;
    }

    private function clearFlashMessages(): void
    {
        /** @var \Zend_Controller_Action_Helper_FlashMessenger $messenger */
        $messenger = Zend_Controller_Action_HelperBroker::getStaticHelper('FlashMessenger');
        foreach ([PaperController::ERROR, PaperController::WARNING, PaperController::SUCCESS, 'error'] as $namespace) {
            $messenger->clearMessages($namespace);
            $messenger->clearCurrentMessages($namespace);
        }
    }
}

/**
 * The rating page with its reports kept in memory, out of the journal files and of the database
 */
/**
 * Gives access to the report built from the grid of the paper (see PaperController::newRatingReport())
 */
final class RatingGridController extends PaperController
{
    public function reportFromGrid(Episciences_Paper $paper, int $reviewerUid): ?Episciences_Rating_Report
    {
        return $this->newRatingReport($paper, $reviewerUid);
    }
}

final class RatingTestController extends PaperController
{
    /** the saved reports are only found once the paper row is locked: saved by a request sent at the same time */
    public static bool $storedOnlyUnderLock = false;

    public static bool $withNoteCriterion = false;

    /** the first criterion accepts a file */
    public static bool $withAttachment = false;

    /** @var array<int|string, list<array<string, mixed>>>|null invitations of the paper, null for the stored ones */
    public static ?array $invitations = null;

    public static function reset(): void
    {
        self::$storedOnlyUnderLock = false;
        self::$withNoteCriterion = false;
        self::$withAttachment = false;
        self::$invitations = null;
    }

    #[\Override]
    protected function newRatingReport(Episciences_Paper $paper, int $reviewerUid): Episciences_Rating_Report
    {
        return RatingTestReport::build((int)$paper->getDocid(), $reviewerUid, self::$withNoteCriterion, self::$withAttachment);
    }

    #[\Override]
    protected function findRatingReport(int $docId, int $reviewerUid): ?Episciences_Rating_Report
    {
        if (self::$storedOnlyUnderLock && !self::isPaperLocked()) {
            return null;
        }

        return RatingTestReport::stored($reviewerUid);
    }

    #[\Override]
    protected function findRatingInvitations(Episciences_Paper $paper): array
    {
        return self::$invitations ?? parent::findRatingInvitations($paper);
    }

    private static function isPaperLocked(): bool
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        if (!$db instanceof RecordingDbAdapter) {
            return false;
        }

        foreach ($db->queries() as $query) {
            if (str_contains($query['sql'], 'FOR UPDATE')) {
                return true;
            }
        }

        return false;
    }
}

/**
 * Rating report kept in memory: its saves are counted, never written
 */
final class RatingTestReport extends Episciences_Rating_Report
{
    public static int $saved = 0;

    public static bool $saveResult = true;

    public static bool $saveError = false;

    /** the saved reports are found by the next requests */
    public static bool $keepSaved = true;

    /** @var array<int, RatingTestReport> saved reports, by reviewer */
    private static array $stored = [];

    public static function reset(): void
    {
        self::$saved = 0;
        self::$saveResult = true;
        self::$saveError = false;
        self::$keepSaved = true;
        self::$stored = [];
    }

    public static function build(int $docId, int $uid, bool $withNoteCriterion = false, bool $withAttachment = false): self
    {
        $report = new self();
        $report->setDocid($docId);
        $report->setUid($uid);
        $criteria = [
            new Episciences_Rating_Criterion([
                'id' => 'item_0',
                'type' => 'criterion',
                'visibility' => 'editors',
                'comment_setting' => 1,
                'attachment_setting' => $withAttachment,
            ]),
        ];
        if ($withNoteCriterion) {
            $criteria[] = new Episciences_Rating_Criterion([
                'id' => 'item_1',
                'type' => 'criterion',
                'visibility' => 'editors',
                'coefficient' => 1,
                'options' => [['value' => 0, 'label' => []], ['value' => 1, 'label' => []]],
            ]);
        }
        $report->setCriteria($criteria);

        return $report;
    }

    /**
     * Report of the reviewer saved before the request
     */
    public static function store(int $uid, int $status, bool $withAttachment = false): void
    {
        $report = self::build(1234, $uid, withAttachment: $withAttachment);
        $report->setStatus($status);
        $report->setCreation_date('2026-01-01 00:00:00');
        self::$stored[$uid] = $report;
    }

    public static function stored(int $uid): ?self
    {
        return self::$stored[$uid] ?? null;
    }

    #[\Override]
    public function getPath(): string
    {
        return dirname(__DIR__, 5) . '/build/rating-reports/';
    }

    #[\Override]
    public function save($path = null, bool $forceDate = false): bool
    {
        if (self::$saveError) {
            throw new RuntimeException('report not written');
        }

        if (!self::$saveResult) {
            return false;
        }

        self::$saved++;
        if (empty($this->getCreation_date())) {
            $this->setCreation_date('2026-01-01 00:00:00');
        }
        if (self::$keepSaved) {
            self::$stored[(int)$this->getUid()] = $this;
        }

        return true;
    }
}
