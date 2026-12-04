<?php

declare(strict_types=1);

namespace unit\modules\journal\controllers;

use AdministratepaperController;
use Ccsd_View_Helper_Message;
use CoiController;
use CommentsController;
use Episciences_Acl;
use Episciences_CommentsManager;
use Episciences_Editor;
use Episciences_EditorsManager;
use Episciences_Paper;
use Episciences_Paper_ConflictsManager;
use Episciences_PapersManager;
use Episciences_Review;
use Episciences_User_Assignment;
use Episciences_User_AssignmentsManager;
use unit\modules\ControllerTestCase;
use Zend_Controller_Action_HelperBroker;
use Zend_Controller_Front;
use Zend_View;
use ZendX_JQuery;

/**
 * Request token checks on CoiController, CommentsController, and AdministratepaperController forms:
 * coi/report, comments/editcomment, comments/addcomment,
 * administratepaper/savenewdeadline, administratepaper/askothereditors, and administratepaper/saverefusedmonitoring.
 */
final class EditorialFormsRequestGuardTest extends ControllerTestCase
{
    private const DOCID = 1234;
    private const PCID = 5678;
    private const AID = 9101;
    private const OWNER_UID = 1111;

    public static function setUpBeforeClass(): void
    {
        if (function_exists('defineVendorJsLibraries')) {
            defineVendorJsLibraries();
        }
    }

    protected function setUp(): void
    {
        self::loadController('journal', 'CoiController');
        self::loadController('journal', 'CommentsController');
        self::loadController('journal', 'AdministratepaperController');

        Episciences_CommentsManager::getCachePool()->clear();
        Episciences_User_AssignmentsManager::getCachePool()->clear();
        $this->clearFlashMessages();
        $this->ensureDefaultRoutes();
    }

    protected function tearDown(): void
    {
        $this->clearFlashMessages();
    }

    // ------------------------------------------------------------------
    // Form builders & view rendering
    // ------------------------------------------------------------------

    public function testCoiFormIncludesAndRendersSessionRequestToken(): void
    {
        $form = Episciences_Paper_ConflictsManager::getCoiForm();
        $element = $form->getElement('csrf_token');

        self::assertNotNull($element);
        self::assertSame($this->requestToken(), $element->getValue());
        self::assertTrue((bool)$element->getIgnore());

        $html = $form->render($this->journalView());

        self::assertStringContainsString('name="csrf_token"', $html);
        self::assertStringContainsString($this->requestToken(), $html);
    }

    public function testEditAuthorCommentFormContainsSessionRequestToken(): void
    {
        $this->givenJournal();

        $form = Episciences_CommentsManager::getEditAuthorCommentForm();
        $element = $form->getElement('csrf_token');

        self::assertNotNull($element);
        self::assertSame($this->requestToken(), $element->getValue());
        self::assertTrue((bool)$element->getIgnore());
    }

    public function testDeadlineFormContainsSessionRequestToken(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_EDITOR]);

        $form = Episciences_PapersManager::getDeadlineForm(self::AID);
        $element = $form->getElement('csrf_token');

        self::assertNotNull($element);
        self::assertSame($this->requestToken(), $element->getValue());
    }

    public function testAskOtherEditorsFormIncludesAndRendersSessionRequestToken(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_SECRETARY]);

        $paper = new Episciences_Paper([
            'DOCID' => self::DOCID,
            'PAPERID' => self::DOCID,
            'RVID' => RVID,
            'UID' => self::OWNER_UID,
            'STATUS' => Episciences_Paper::STATUS_BEING_REVIEWED,
        ]);

        $editor = new Episciences_Editor([
            'UID' => 3333,
            'SCREEN_NAME' => 'Other Editor',
            'EMAIL' => 'editor@example.org',
        ]);

        $form = Episciences_PapersManager::getAskOtherEditorsForm(
            ['id' => self::DOCID, 'subject' => 'Subject', 'body' => 'Body'],
            [3333 => $editor],
            $paper
        );
        $element = $form->getElement('csrf_token');

        self::assertNotNull($element);
        self::assertSame($this->requestToken(), $element->getValue());

        $html = $form->render($this->journalView());

        self::assertStringContainsString('name="csrf_token"', $html);
        self::assertStringContainsString($this->requestToken(), $html);
    }

    public function testRefusedMonitoringFormContainsSessionRequestToken(): void
    {
        $form = Episciences_EditorsManager::getRefusedMonitoringForm(self::DOCID);
        $element = $form->getElement('csrf_token');

        self::assertNotNull($element);
        self::assertSame($this->requestToken(), $element->getValue());
    }

    // ------------------------------------------------------------------
    // Data providers
    // ------------------------------------------------------------------

    /**
     * @return iterable<string, array{?string}>
     */
    public static function missingOrInvalidTokens(): iterable
    {
        yield 'missing token' => [null];
        yield 'invalid token' => ['invalid-token'];
    }

    // ------------------------------------------------------------------
    // CoiController::reportAction
    // ------------------------------------------------------------------

    /**
     * @dataProvider missingOrInvalidTokens
     */
    public function testCoiReportRejectsMissingOrInvalidRequestToken(?string $token): void
    {
        $this->givenJournal([Episciences_Review::SETTING_SYSTEM_IS_COI_ENABLED => '1']);
        $this->givenPaper();
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_EDITOR]);

        $post = [
            'id' => (string)self::DOCID,
            'coiReport' => 'yes',
            'message' => 'Conflict note',
        ];
        if ($token !== null) {
            $post['csrf_token'] = $token;
        }

        $request = $this->postRequest($post)->setControllerName('coi');
        $result = $this->dispatch(CoiController::class, 'report', $request);

        self::assertNull($result->redirectUrl());
        self::assertSame(
            ['Le formulaire a expiré ou la requête est invalide. Veuillez réessayer.'],
            $this->flashMessages(Ccsd_View_Helper_Message::MSG_ERROR)
        );
        self::assertSame([], $this->db->inserts(), 'no conflict recorded');
        self::assertSame([], $this->db->updates(), 'nothing updated');
    }

    // ------------------------------------------------------------------
    // CommentsController::editcommentAction & addcommentAction
    // ------------------------------------------------------------------

    /**
     * @dataProvider missingOrInvalidTokens
     */
    public function testEditCommentRejectsMissingOrInvalidRequestToken(?string $token): void
    {
        $this->givenJournal();
        $this->givenPaper(Episciences_Paper::STATUS_SUBMITTED);
        $this->givenAuthorComment();
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_AUTHOR], self::OWNER_UID);

        $post = ['author_comment' => 'Updated cover letter'];
        if ($token !== null) {
            $post['csrf_token'] = $token;
        }

        $request = $this->postRequest($post, false, ['pcid' => self::PCID])->setControllerName('comments');
        $result = $this->dispatch(CommentsController::class, 'editcomment', $request);

        self::assertNull($result->redirectUrl());
        self::assertSame(
            ['Le formulaire a expiré ou la requête est invalide. Veuillez réessayer.'],
            $this->flashMessages(Ccsd_View_Helper_Message::MSG_ERROR)
        );
        self::assertSame([], $this->db->inserts(), 'nothing inserted');
        self::assertSame([], $this->db->updates(), 'nothing updated');
    }

    /**
     * @dataProvider missingOrInvalidTokens
     */
    public function testAddCommentRejectsMissingOrInvalidRequestToken(?string $token): void
    {
        $this->givenJournal();
        $this->givenPaper(Episciences_Paper::STATUS_SUBMITTED);
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_AUTHOR], self::OWNER_UID);

        $post = ['author_comment' => 'New cover letter'];
        if ($token !== null) {
            $post['csrf_token'] = $token;
        }

        $request = $this->postRequest($post, false, ['docid' => self::DOCID])->setControllerName('comments');
        $result = $this->dispatch(CommentsController::class, 'addcomment', $request);

        self::assertNull($result->redirectUrl());
        self::assertSame(
            ['Le formulaire a expiré ou la requête est invalide. Veuillez réessayer.'],
            $this->flashMessages(Ccsd_View_Helper_Message::MSG_ERROR)
        );
        self::assertSame([], $this->db->inserts(), 'nothing inserted');
        self::assertSame([], $this->db->updates(), 'nothing updated');
    }

    // ------------------------------------------------------------------
    // AdministratepaperController::savenewdeadlineAction
    // ------------------------------------------------------------------

    public function testSaveNewDeadlineRejectsGetWith405(): void
    {
        $this->givenJournal();
        $this->givenPaper();
        $this->givenReviewerAssignment();
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_SECRETARY]);

        $result = $this->dispatch(
            AdministratepaperController::class,
            'savenewdeadline',
            $this->getRequest([], ['aid' => self::AID])
        );

        self::assertSame(405, $result->statusCode());
        $json = json_decode($result->output, true);
        self::assertIsArray($json);
        self::assertSame(0, $json['status']);
        self::assertSame([], $this->db->updates(), 'deadline not updated');
    }

    /**
     * @dataProvider missingOrInvalidTokens
     */
    public function testSaveNewDeadlineRejectsMissingOrInvalidToken(?string $token): void
    {
        $this->givenJournal();
        $this->givenPaper();
        $this->givenReviewerAssignment();
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_SECRETARY]);

        $post = [
            'deadline' => '2026-06-01',
            'subject' => 'Deadline updated',
            'body' => 'Please review',
        ];
        if ($token !== null) {
            $post['csrf_token'] = $token;
        }

        $result = $this->dispatch(
            AdministratepaperController::class,
            'savenewdeadline',
            $this->postRequest($post, false, ['aid' => self::AID])
        );

        self::assertSame(403, $result->statusCode());
        $json = json_decode($result->output, true);
        self::assertIsArray($json);
        self::assertSame(0, $json['status']);
        self::assertSame([], $this->db->updates(), 'deadline not updated');
    }

    public function testSaveNewDeadlineRejectsPaperOfAnotherJournal(): void
    {
        $this->givenJournal();
        $this->givenPaper(Episciences_Paper::STATUS_BEING_REVIEWED, RVID + 1);
        $this->givenReviewerAssignment();
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_SECRETARY]);

        $post = [
            'deadline' => '2026-06-01',
            'subject' => 'Deadline updated',
            'body' => 'Please review',
        ];

        $result = $this->dispatch(
            AdministratepaperController::class,
            'savenewdeadline',
            $this->postRequest($post, true, ['aid' => self::AID])
        );

        self::assertSame(403, $result->statusCode());
        $json = json_decode($result->output, true);
        self::assertIsArray($json);
        self::assertSame(0, $json['status']);
        self::assertSame([], $this->db->updates(), 'deadline not updated');
    }

    // ------------------------------------------------------------------
    // AdministratepaperController::askothereditorsAction
    // ------------------------------------------------------------------

    /**
     * @dataProvider missingOrInvalidTokens
     */
    public function testAskOtherEditorsRejectsMissingOrInvalidToken(?string $token): void
    {
        $this->givenJournal();
        $this->givenPaper();
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_SECRETARY]);

        $post = [
            'editor_3333' => 'on',
            'askothereditorssubject' => 'Opinion needed',
            'askothereditorsmessage' => 'What do you think?',
        ];
        if ($token !== null) {
            $post['csrf_token'] = $token;
        }

        $result = $this->dispatch(
            AdministratepaperController::class,
            'askothereditors',
            $this->postRequest($post, false, ['id' => self::DOCID])
        );

        self::assertSame('/administratepaper/view/id/' . self::DOCID, $result->redirectUrl());
        self::assertSame(
            ['Le formulaire a expiré ou la requête est invalide. Veuillez réessayer.'],
            $this->flashMessages(Ccsd_View_Helper_Message::MSG_ERROR)
        );
        self::assertSame([], $this->db->inserts(), 'nothing inserted');
    }

    // ------------------------------------------------------------------
    // AdministratepaperController::saverefusedmonitoringAction
    // ------------------------------------------------------------------

    /**
     * @dataProvider missingOrInvalidTokens
     */
    public function testSaveRefusedMonitoringRejectsMissingOrInvalidToken(?string $token): void
    {
        $this->givenJournal();
        $this->givenPaper();
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_EDITOR]);

        $post = [
            'confirm_refused_monitoring' => 'Confirmer',
            'refused_monitoring_comment' => 'Out of scope',
        ];
        if ($token !== null) {
            $post['csrf_token'] = $token;
        }

        $request = $this->postRequest($post)->setQuery(['id' => self::DOCID]);
        $result = $this->dispatch(AdministratepaperController::class, 'saverefusedmonitoring', $request);

        self::assertSame('/administratepaper/assigned', $result->redirectUrl());
        self::assertSame(
            ['Le formulaire a expiré ou la requête est invalide. Veuillez réessayer.'],
            $this->flashMessages(Ccsd_View_Helper_Message::MSG_ERROR)
        );
        self::assertSame([], $this->db->inserts(), 'no refusal comment inserted');
        self::assertSame([], $this->db->updates(), 'no assignment updated');
    }

    // ------------------------------------------------------------------
    // Fixtures & helpers
    // ------------------------------------------------------------------

    private function givenPaper(int $status = Episciences_Paper::STATUS_BEING_REVIEWED, int $rvid = RVID): void
    {
        $this->db->respondTo('/FROM `PAPERS`/', [[
            'DOCID' => self::DOCID,
            'PAPERID' => self::DOCID,
            'RVID' => $rvid,
            'VID' => 0,
            'SID' => 0,
            'UID' => self::OWNER_UID,
            'STATUS' => $status,
            'VERSION' => 1,
            'IDENTIFIER' => '42',
            'REPOID' => 1,
            'DOI' => '',
            'FLAG' => 'submitted',
            'WHEN' => '2026-01-01 00:00:00',
            'SUBMISSION_DATE' => '2026-01-01 00:00:00',
            'MODIFICATION_DATE' => '2026-01-01 00:00:00',
        ]]);
    }

    private function givenAuthorComment(): void
    {
        $this->db->respondTo('/FROM `' . preg_quote(T_PAPER_COMMENTS, '/') . '`/', [[
            'PCID' => self::PCID,
            'PARENTID' => null,
            'TYPE' => Episciences_CommentsManager::TYPE_AUTHOR_COMMENT,
            'DOCID' => self::DOCID,
            'UID' => self::OWNER_UID,
            'SCREEN_NAME' => 'Author',
            'MESSAGE' => 'Initial cover letter',
            'FILE' => null,
            'OPTIONS' => null,
            'DEADLINE' => null,
            'WHEN' => '2026-01-01 00:00:00',
        ]]);
    }

    private function givenReviewerAssignment(): void
    {
        $this->db->respondTo('/FROM `' . preg_quote(T_ASSIGNMENTS, '/') . '`/', [[
            'ID' => self::AID,
            'RVID' => RVID,
            'ITEMID' => self::DOCID,
            'ITEM' => 'paper',
            'UID' => 4444,
            'TMP_USER' => 0,
            'ROLEID' => Episciences_User_Assignment::ROLE_REVIEWER,
            'STATUS' => Episciences_User_Assignment::STATUS_ACTIVE,
            'WHEN' => '2026-01-01 00:00:00',
            'DEADLINE' => '2026-05-01 00:00:00',
        ]]);
    }

    private function journalView(): Zend_View
    {
        $view = new Zend_View();
        ZendX_JQuery::enableView($view);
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
        foreach ([Ccsd_View_Helper_Message::MSG_ERROR, 'warning', 'success', 'error'] as $namespace) {
            $this->flashMessages($namespace);
        }
    }
}
