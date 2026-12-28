<?php

declare(strict_types=1);

namespace unit\modules\journal\controllers;

use AdministratepaperController;
use Ccsd_Db_Adapter_Cas;
use Ccsd_User_Models_UserMapper;
use Ccsd_View_Helper_Message;
use Episciences\Security\AccessLog;
use Episciences\Tca\Config\JournalSettings;
use Episciences\Tca\Http\RetryPolicy;
use Episciences\Tca\TcaServices;
use Episciences_Acl;
use Episciences_CommentsManager;
use Episciences_Paper;
use Episciences_Paper_Conflict;
use Episciences_Paper_Logger;
use Episciences_Rating_Grid;
use Episciences_Review;
use Episciences_User_Assignment;
use Episciences_User_AssignmentsManager;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionProperty;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use unit\library\Episciences\Security\SecurityLogCaptureTrait;
use unit\modules\ControllerTestCase;
use unit\library\Episciences\Tca\Repository\TcaTestDatabase;
use unit\library\Episciences\Tca\TcaTestTrait;
use unit\modules\support\RecordingDbAdapter;
use unit\modules\support\ServicesStubAdministratepaperController;
use Zend_Controller_Action_HelperBroker;
use Zend_Controller_Front;
use Zend_Db_Adapter_Abstract;
use Zend_Locale;
use Zend_Registry;

require_once dirname(__DIR__, 3) . '/library/Episciences/Security/SecurityLogCaptureTrait.php';

/**
 * Reviewer invitation acceptance, copy-editing status actions, paper view guards,
 * and paper listing parameters in AdministratepaperController.
 */
final class AdministratepaperResidualWorkflowAndViewsTest extends ControllerTestCase
{
    use TcaTestTrait;
    use SecurityLogCaptureTrait;

    private const int DOCID = 12;
    private const int AID = 5;
    private const int INVITATION_ID = 3;
    private const int TMP_REVIEWER_ID = 77;
    private const int OTHER_RVID = 9999;
    private const int AUTHOR_UID = 99;
    private const int CO_AUTHOR_UID = 14;
    private const int CONFLICTED_UID = 15;
    private const int EDITOR_UID = 12;

    private mixed $previousLocale = null;

    /** @var array<string, mixed>|null */
    private ?array $previousReviewSettings = null;

    private ?Zend_Db_Adapter_Abstract $previousCasAdapter = null;

    /** @var array<string, string> */
    private array $journalSettings = [];

    private ?int $paperRvid = RVID;

    private int $paperVid = 0;

    private int $paperStatus = Episciences_Paper::STATUS_BEING_REVIEWED;

    private ?int $assignmentRvid = RVID;

    private int $assignmentUid = self::EDITOR_UID;

    private int $assignmentIsTmp = 0;

    private ?int $assignmentInvitationId = self::INVITATION_ID;

    private bool $withInvitation = false;

    /** The reviewer was invited again since the invitation (Episciences_User_AssignmentsManager::hasNewerReviewerAssignment()) */
    private bool $reviewerReinvited = false;

    private bool $withCoAuthorAndConflicts = false;

    private bool $casOnlyInactiveMatch = false;

    private bool $emptyPaperListQuery = false;

    /** @var list<int> */
    private array $paperEditorUids = [];

    /** @var list<int> */
    private array $paperCopyEditorUids = [];

    /** @var list<int> */
    private array $journalEditorUids = [self::EDITOR_UID, self::AUTHOR_UID, self::CO_AUTHOR_UID, self::CONFLICTED_UID];

    /** @var list<int> */
    private array $casEmailMatchingUids = [];

    #[\Override]
    public static function setUpBeforeClass(): void
    {
        self::loadController('journal', 'AdministratepaperController');
        require_once dirname(__DIR__, 2) . '/support/ServicesStubAdministratepaperController.php';
    }

    #[\Override]
    protected function setUp(): void
    {
        $registry = Zend_Registry::getInstance();
        $this->previousLocale = $registry->isRegistered('Zend_Locale') ? $registry->get('Zend_Locale') : null;
        $registry->set('Zend_Locale', new Zend_Locale('en_US'));
        $this->previousReviewSettings = $registry->isRegistered('reviewSettings') ? $registry->get('reviewSettings') : null;
        $registry->set('reviewSettings', []);

        $this->paperVid = 0;
        Episciences_User_AssignmentsManager::setCachePool(new ArrayAdapter(0, false));
        Episciences_CommentsManager::getCachePool()->clear();
        Zend_Controller_Action_HelperBroker::getStaticHelper('viewRenderer')->view?->clearVars();
        $this->ensureDefaultRoutes();
        $this->clearFlashMessages();
        $this->registerDynamicFixtures();
        $this->setUpAccountFixtures();
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->clearFlashMessages();
        $this->paperVid = 0;
        Episciences_User_AssignmentsManager::setCachePool(new ArrayAdapter(0, false));
        self::accountCache([]);
        (new ReflectionProperty(Ccsd_Db_Adapter_Cas::class, 'cas_adapter'))->setValue(null, $this->previousCasAdapter);
        if ($this->previousLocale !== null) {
            Zend_Registry::set('Zend_Locale', $this->previousLocale);
        } else {
            Zend_Registry::getInstance()->offsetUnset('Zend_Locale');
        }
        if ($this->previousReviewSettings === null) {
            Zend_Registry::getInstance()->offsetUnset('reviewSettings');
        } else {
            Zend_Registry::set('reviewSettings', $this->previousReviewSettings);
        }
    }

    // ------------------------------------------------------------------
    // acceptreviewerinvitation and saveacceptreviewerinvitation
    // ------------------------------------------------------------------

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function malformedAssignmentIds(): iterable
    {
        yield 'zero' => ['0'];
        yield 'negative' => ['-5'];
        yield 'decimal' => ['1.5'];
        yield 'text' => ['abc'];
        yield 'array' => [['5']];
    }

    #[DataProvider('malformedAssignmentIds')]
    public function testAcceptInvitationFormRejectsMalformedAssignmentIdWithBadRequest(mixed $aid): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);

        $result = $this->dispatch(
            AdministratepaperController::class,
            'acceptreviewerinvitation',
            $this->xhrPostRequest([], false, ['aid' => $aid])
        );

        self::assertSame(400, $result->statusCode());
        self::assertSame('Id invalide', $result->view?->errorMessage);
        self::assertSame([], $this->db->selects());
        $this->assertNothingWritten();
    }

    public function testAcceptInvitationMessageLeavesNothingToSubmit(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);

        $result = $this->dispatch(
            AdministratepaperController::class,
            'acceptreviewerinvitation',
            $this->xhrPostRequest([], false, ['aid' => '0'])
        );
        $html = (string)$result->view?->render('administratepaper/acceptreviewerinvitation.phtml');

        self::assertStringContainsString('data-modal-hide-submit', $html);
        self::assertStringNotContainsString('<form', $html);
    }

    #[DataProvider('malformedAssignmentIds')]
    public function testSaveAcceptInvitationRejectsMalformedAssignmentIdWithBadRequest(mixed $aid): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);

        $result = $this->dispatch(
            AdministratepaperController::class,
            'saveacceptreviewerinvitation',
            $this->xhrPostRequest([], false, ['aid' => $aid])
        );

        self::assertSame(400, $result->statusCode());
        self::assertSame(['status' => 0, 'message' => 'Id invalide'], $result->json());
        self::assertSame([], $this->db->selects());
        $this->assertNothingWritten();
    }

    public function testSaveAcceptInvitationRejectsNonPostRequestWithMethodNotAllowed(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);

        $result = $this->dispatch(
            AdministratepaperController::class,
            'saveacceptreviewerinvitation',
            $this->getRequest([], ['aid' => (string)self::AID])
        );

        self::assertSame(405, $result->statusCode());
        $json = $result->json();
        self::assertIsArray($json);
        self::assertSame(0, $json['status']);
        self::assertSame([], $this->db->selects());
        $this->assertNothingWritten();
    }

    public function testSaveAcceptInvitationRejectsMissingAndArrayFormParameters(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $this->withInvitation = true;

        $missingCsrf = $this->dispatch(
            AdministratepaperController::class,
            'saveacceptreviewerinvitation',
            $this->xhrPostRequest([], false, ['aid' => (string)self::AID])
        );
        self::assertSame(403, $missingCsrf->statusCode());
        $missingJson = $missingCsrf->json();
        self::assertIsArray($missingJson);
        self::assertSame(0, $missingJson['status']);

        $arrayToken = $this->dispatch(
            AdministratepaperController::class,
            'saveacceptreviewerinvitation',
            $this->xhrPostRequest(['accept_invitation_' . self::AID => ['bad']], false, ['aid' => (string)self::AID])
        );
        self::assertSame(400, $arrayToken->statusCode());
        $arrayJson = $arrayToken->json();
        self::assertIsArray($arrayJson);
        self::assertSame(0, $arrayJson['status']);

        $token = $this->formToken('accept_invitation_' . self::AID);
        $arrayLogin = $this->dispatch(
            AdministratepaperController::class,
            'saveacceptreviewerinvitation',
            $this->xhrPostRequest($token + ['preferred_login' => ['alice']], false, ['aid' => (string)self::AID])
        );
        self::assertSame(400, $arrayLogin->statusCode());
        $this->assertNothingWritten();
    }

    public function testAcceptInvitationFormSetsNotFoundAndForbiddenStatusCodes(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $this->withInvitation = true;
        $this->assignmentRvid = self::OTHER_RVID;
        $this->paperRvid = self::OTHER_RVID;

        $otherJournal = $this->dispatch(
            AdministratepaperController::class,
            'acceptreviewerinvitation',
            $this->xhrPostRequest([], false, ['aid' => (string)self::AID])
        );
        self::assertSame(404, $otherJournal->statusCode());
        self::assertSame("Impossible de retrouver l'invitation", $otherJournal->view?->errorMessage);

        $this->logInAs([Episciences_Acl::ROLE_GUEST_EDITOR]);
        Episciences_User_AssignmentsManager::setCachePool(new ArrayAdapter(0, false));
        $this->assignmentRvid = RVID;
        $this->paperRvid = RVID;

        $unassigned = $this->dispatch(
            AdministratepaperController::class,
            'acceptreviewerinvitation',
            $this->xhrPostRequest([], false, ['aid' => (string)self::AID])
        );
        self::assertSame(403, $unassigned->statusCode());
        self::assertSame("Vous n'avez pas les droits suffisants pour effectuer cette action", $unassigned->view?->errorMessage);
    }

    public function testSaveAcceptInvitationSetsNotFoundWhenAssignmentHasNoInvitation(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $this->withInvitation = false;
        $this->assignmentInvitationId = null;

        $result = $this->dispatch(
            AdministratepaperController::class,
            'saveacceptreviewerinvitation',
            $this->xhrPostRequest($this->formToken('accept_invitation_' . self::AID), false, ['aid' => (string)self::AID])
        );

        self::assertSame(404, $result->statusCode());
        self::assertSame(['status' => 0, 'message' => "Impossible de retrouver l'invitation"], $result->json());
        $this->assertNothingWritten();
    }

    /**
     * @return iterable<string, array{int, int, bool}>
     */
    public static function ineligibleAcceptanceTargets(): iterable
    {
        yield 'known contributor' => [self::AUTHOR_UID, 0, false];
        yield 'known co-author' => [self::CO_AUTHOR_UID, 0, false];
        yield 'known conflicted user' => [self::CONFLICTED_UID, 0, true];
        yield 'temporary invitation matching contributor email' => [self::AUTHOR_UID, 1, false];
        yield 'temporary invitation matching co-author email' => [self::CO_AUTHOR_UID, 1, false];
        yield 'temporary invitation matching conflicted email' => [self::CONFLICTED_UID, 1, true];
    }

    #[DataProvider('ineligibleAcceptanceTargets')]
    public function testAcceptInvitationRefusesIneligibleTargetAccount(
        int $targetUid,
        int $isTmp,
        bool $coiEnabled
    ): void {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $this->applyJournalSettings($coiEnabled ? [Episciences_Review::SETTING_SYSTEM_IS_COI_ENABLED => '1'] : []);
        $this->withInvitation = true;
        $this->withCoAuthorAndConflicts = true;
        $this->assignmentIsTmp = $isTmp;
        $this->assignmentUid = $isTmp === 1 ? self::TMP_REVIEWER_ID : $targetUid;
        $this->casEmailMatchingUids = $isTmp === 1 ? [$targetUid] : [];

        $preview = $this->dispatch(
            AdministratepaperController::class,
            'acceptreviewerinvitation',
            $this->xhrPostRequest([], false, ['aid' => (string)self::AID])
        );

        self::assertSame(200, $preview->statusCode());
        self::assertSame('Cette personne ne peut pas être invitée à relire cet article.', $preview->view?->errorMessage);
        self::assertFalse(isset($preview->view->csrfInput));
        // Status 200: only the marker of the message tells the modal to hide its OK button
        self::assertStringContainsString(
            'data-modal-hide-submit',
            (string)$preview->view?->render('administratepaper/acceptreviewerinvitation.phtml')
        );
        self::assertSame(
            [[AccessLog::HTTP_FORBIDDEN, 'reviewer_not_eligible', self::DOCID, $targetUid]],
            $this->loggedEvents('reason', 'docid', 'reviewer_uid')
        );

        $save = $this->dispatch(
            AdministratepaperController::class,
            'saveacceptreviewerinvitation',
            $this->xhrPostRequest($this->formToken('accept_invitation_' . self::AID), false, ['aid' => (string)self::AID])
        );

        self::assertSame(403, $save->statusCode());
        self::assertSame(
            ['status' => 0, 'message' => 'Cette personne ne peut pas être invitée à relire cet article.'],
            $save->json()
        );
        self::assertSame(
            [
                [AccessLog::HTTP_FORBIDDEN, 'reviewer_not_eligible', self::DOCID, $targetUid],
                [AccessLog::HTTP_FORBIDDEN, 'reviewer_not_eligible', self::DOCID, $targetUid],
            ],
            $this->loggedEvents('reason', 'docid', 'reviewer_uid')
        );
        $this->assertNothingWritten();
    }

    public function testAcceptInvitationRefusesInvitationOfReviewerInvitedAgain(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $this->withInvitation = true;
        $this->reviewerReinvited = true;
        $message = 'Ce relecteur a été invité de nouveau depuis cette invitation : acceptez plutôt sa nouvelle invitation.';

        $preview = $this->dispatch(
            AdministratepaperController::class,
            'acceptreviewerinvitation',
            $this->xhrPostRequest([], false, ['aid' => (string)self::AID])
        );

        self::assertSame(200, $preview->statusCode());
        self::assertSame($message, $preview->view?->errorMessage);
        self::assertFalse(isset($preview->view->csrfInput));

        $save = $this->dispatch(
            AdministratepaperController::class,
            'saveacceptreviewerinvitation',
            $this->xhrPostRequest($this->formToken('accept_invitation_' . self::AID), false, ['aid' => (string)self::AID])
        );

        self::assertSame(409, $save->statusCode());
        self::assertSame(['status' => 0, 'message' => $message], $save->json());
        $this->assertNothingWritten();
    }

    public function testAcceptInvitationAllowsConflictedAccountWhenCoiDisabled(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $this->withInvitation = true;
        $this->withCoAuthorAndConflicts = true;
        $this->assignmentUid = self::CONFLICTED_UID;

        $preview = $this->dispatch(
            AdministratepaperController::class,
            'acceptreviewerinvitation',
            $this->xhrPostRequest([], false, ['aid' => (string)self::AID])
        );

        self::assertSame(200, $preview->statusCode());
        self::assertFalse(isset($preview->view->errorMessage));
        self::assertSame('user' . self::CONFLICTED_UID . '@example.org', $preview->view?->reviewerEmail);
        self::assertSame([], $this->loggedEvents());
    }

    public function testAcceptInvitationRefusesTemporaryEmailMatchingInactiveIneligibleCasAccount(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $this->withInvitation = true;
        $this->withCoAuthorAndConflicts = true;
        $this->assignmentIsTmp = 1;
        $this->assignmentUid = self::TMP_REVIEWER_ID;
        $this->casEmailMatchingUids = [self::CO_AUTHOR_UID];
        $this->casOnlyInactiveMatch = true;

        $save = $this->dispatch(
            AdministratepaperController::class,
            'saveacceptreviewerinvitation',
            $this->xhrPostRequest($this->formToken('accept_invitation_' . self::AID), false, ['aid' => (string)self::AID])
        );

        self::assertSame(403, $save->statusCode());
        self::assertSame(
            ['status' => 0, 'message' => 'Cette personne ne peut pas être invitée à relire cet article.'],
            $save->json()
        );
        self::assertSame(
            [[AccessLog::HTTP_FORBIDDEN, 'reviewer_not_eligible', self::DOCID, self::CO_AUTHOR_UID]],
            $this->loggedEvents('reason', 'docid', 'reviewer_uid')
        );
        $this->assertNothingWritten();
    }

    public function testSaveAcceptInvitationAcceptsEligibleKnownReviewer(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $this->applyJournalSettings([Episciences_Review::SETTING_INVITATION_DEADLINE => '1 month']);
        $this->db->recordPreparedStatements();
        $this->withInvitation = true;
        $this->assignmentUid = self::EDITOR_UID;

        do {
            $vid = random_int(900000, 999999);
            $filename = 'grid_' . $vid . '.xml';
            $gridFile = REVIEW_GRIDS_PATH . $filename;
        } while (file_exists($gridFile));

        $grid = new Episciences_Rating_Grid(['filename' => $filename]);
        $grid->setCriteria([]);
        self::assertTrue($grid->save(REVIEW_GRIDS_PATH));

        $reportFile = REVIEW_FILES_PATH . self::DOCID . '/reports/' . self::EDITOR_UID . '/report.xml';
        $reportExistedBefore = file_exists($reportFile);
        $this->paperVid = $vid;

        try {
            $save = $this->dispatch(
                AdministratepaperController::class,
                'saveacceptreviewerinvitation',
                $this->xhrPostRequest($this->formToken('accept_invitation_' . self::AID), false, ['aid' => (string)self::AID])
            );

            self::assertSame(200, $save->statusCode());
            self::assertSame(['status' => 1, 'id' => self::AID], $save->json());
            self::assertSame([], $this->loggedEvents());
            self::assertNotEmpty($this->db->inserts());
        } finally {
            $this->paperVid = 0;
            if (file_exists($gridFile)) {
                @unlink($gridFile);
            }
            if (!$reportExistedBefore && file_exists($reportFile)) {
                @unlink($reportFile);
            }
        }
    }

    // ------------------------------------------------------------------
    // checkAction x5 and acceptedaskauthorvalidation
    // ------------------------------------------------------------------

    /**
     * @return iterable<string, array{string, mixed}>
     */
    public static function malformedIdsForCheckActions(): iterable
    {
        foreach ([
            'waitingforauthorsources',
            'waitingforauthorformatting',
            'reviewformattingdeposed',
            'copyeditingacceptfinalversion',
        ] as $action) {
            yield "$action negative" => [$action, '-1'];
            yield "$action text" => [$action, 'abc'];
            yield "$action array" => [$action, [self::DOCID]];
        }
    }

    #[DataProvider('malformedIdsForCheckActions')]
    public function testCheckActionsRejectMalformedIdWithMaskedNotFound(string $action, mixed $docId): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);

        $result = $this->dispatch(
            AdministratepaperController::class,
            $action,
            $this->postRequest([], true, ['id' => $docId])
        );

        self::assertSame('/administratepaper/list', $result->redirectUrl());
        self::assertSame(
            ['Le document demandé n’existe pas.'],
            $this->flashMessages(Ccsd_View_Helper_Message::MSG_ERROR)
        );
        self::assertSame(
            [[AccessLog::NOT_FOUND_MASKED, 'paper_not_in_journal', null]],
            $this->loggedEvents('reason', 'docid')
        );
        $this->assertNothingWritten();
    }

    public function testCheckActionAnswersUnknownAndOtherJournalPaperIdentically(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $this->paperRvid = null;

        $unknown = $this->dispatch(
            AdministratepaperController::class,
            'waitingforauthorsources',
            $this->postRequest([
                'authorSourcesRequestSubject' => 'Subject',
                'authorSourcesRequestMessage' => 'Body',
            ], true, ['id' => (string)self::DOCID])
        );
        $unknownFlash = $this->flashMessages(Ccsd_View_Helper_Message::MSG_ERROR);
        $this->clearFlashMessages();

        $this->paperRvid = self::OTHER_RVID;
        $otherJournal = $this->dispatch(
            AdministratepaperController::class,
            'waitingforauthorsources',
            $this->postRequest([
                'authorSourcesRequestSubject' => 'Subject',
                'authorSourcesRequestMessage' => 'Body',
            ], true, ['id' => (string)self::DOCID])
        );

        self::assertSame('/administratepaper/list', $unknown->redirectUrl());
        self::assertSame($unknown->redirectUrl(), $otherJournal->redirectUrl());
        self::assertSame(['Le document demandé n’existe pas.'], $unknownFlash);
        self::assertSame($unknownFlash, $this->flashMessages(Ccsd_View_Helper_Message::MSG_ERROR));
        self::assertSame(
            [
                [AccessLog::NOT_FOUND_MASKED, 'paper_not_in_journal', self::DOCID],
                [AccessLog::NOT_FOUND_MASKED, 'paper_not_in_journal', self::DOCID],
            ],
            $this->loggedEvents('reason', 'docid')
        );
        foreach ($this->paperQueries() as $sql) {
            self::assertMatchesRegularExpression('/\bRVID = ' . RVID . '\b/', $sql);
        }
        $this->assertNothingWritten();
    }

    public function testCheckActionRefusesDeletedPaperAndDeclaredConflict(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $this->paperStatus = Episciences_Paper::STATUS_DELETED;

        $deleted = $this->dispatch(
            AdministratepaperController::class,
            'waitingforauthorsources',
            $this->postRequest([], true, ['id' => (string)self::DOCID])
        );

        self::assertSame('/administratepaper/list', $deleted->redirectUrl());
        self::assertSame(
            [[AccessLog::HTTP_FORBIDDEN, 'deleted_or_removed', self::DOCID]],
            $this->loggedEvents('reason', 'docid')
        );
        $this->clearFlashMessages();

        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_EDITOR], self::CONFLICTED_UID);
        $this->applyJournalSettings([Episciences_Review::SETTING_SYSTEM_IS_COI_ENABLED => '1']);
        $this->paperStatus = Episciences_Paper::STATUS_BEING_REVIEWED;
        $this->withCoAuthorAndConflicts = true;

        $conflicted = $this->dispatch(
            AdministratepaperController::class,
            'waitingforauthorsources',
            $this->postRequest([], true, ['id' => (string)self::DOCID])
        );

        self::assertSame('/administratepaper/assigned', $conflicted->redirectUrl());
        self::assertSame(
            [
                [AccessLog::HTTP_FORBIDDEN, 'deleted_or_removed', self::DOCID],
                [AccessLog::HTTP_FORBIDDEN, 'conflict_of_interest', self::DOCID],
            ],
            $this->loggedEvents('reason', 'docid')
        );
        $this->assertNothingWritten();
    }

    public function testCheckActionRejectsNonStringSubjectOrMessageWithoutWriting(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);

        $result = $this->dispatch(
            AdministratepaperController::class,
            'waitingforauthorsources',
            $this->postRequest([
                'authorSourcesRequestSubject' => ['Subject'],
                'authorSourcesRequestMessage' => 'Body',
            ], true, ['id' => (string)self::DOCID])
        );

        self::assertSame('/administratepaper/view/id/' . self::DOCID, $result->redirectUrl());
        self::assertSame(
            ["Les modifications n'ont pas abouti !"],
            $this->flashMessages(Ccsd_View_Helper_Message::MSG_ERROR)
        );
        self::assertSame([], $this->flashMessages('success'));
        $this->assertNothingWritten();
    }

    public function testAcceptedAskAuthorValidationRequiresSettingAndAllowedRole(): void
    {
        // Setting disabled: secretary is refused
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);

        $disabled = $this->dispatch(
            AdministratepaperController::class,
            'acceptedaskauthorvalidation',
            $this->postRequest([
                'acceptedAskAuthorValidationSubject' => 'Subject',
                'acceptedAskAuthorValidationMessage' => 'Body',
            ], true, ['id' => (string)self::DOCID])
        );

        self::assertSame('/administratepaper/list', $disabled->redirectUrl());
        self::assertSame(
            [[AccessLog::ACCESS_REDIRECTED, 'final_version_request_not_allowed', self::DOCID]],
            $this->loggedEvents('reason', 'docid')
        );
        $this->clearFlashMessages();

        // Setting enabled, editor only (neither secretary nor copy editor): refused
        $this->applyJournalSettings([Episciences_Review::SETTING_SYSTEM_PAPER_FINAL_DECISION_ALLOW_REVISION => '1']);
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_EDITOR]);

        $editor = $this->dispatch(
            AdministratepaperController::class,
            'acceptedaskauthorvalidation',
            $this->postRequest([
                'acceptedAskAuthorValidationSubject' => 'Subject',
                'acceptedAskAuthorValidationMessage' => 'Body',
            ], true, ['id' => (string)self::DOCID])
        );

        self::assertSame('/administratepaper/assigned', $editor->redirectUrl());
        self::assertSame(
            [
                [AccessLog::ACCESS_REDIRECTED, 'final_version_request_not_allowed', self::DOCID],
                [AccessLog::ACCESS_REDIRECTED, 'final_version_request_not_allowed', self::DOCID],
            ],
            $this->loggedEvents('reason', 'docid')
        );

        $xhrRefusal = $this->dispatch(
            AdministratepaperController::class,
            'acceptedaskauthorvalidation',
            $this->xhrPostRequest([
                'acceptedAskAuthorValidationSubject' => 'Subject',
                'acceptedAskAuthorValidationMessage' => 'Body',
            ], true, ['id' => (string)self::DOCID])
        );

        self::assertSame(403, $xhrRefusal->statusCode());
        self::assertSame(
            [
                [AccessLog::ACCESS_REDIRECTED, 'final_version_request_not_allowed', self::DOCID],
                [AccessLog::ACCESS_REDIRECTED, 'final_version_request_not_allowed', self::DOCID],
                [AccessLog::HTTP_FORBIDDEN, 'final_version_request_not_allowed', self::DOCID],
            ],
            $this->loggedEvents('reason', 'docid')
        );
        $this->assertNothingWritten();
    }

    public function testAcceptedAskAuthorValidationAllowsAssignedCopyEditorWhenSettingEnabled(): void
    {
        $this->applyJournalSettings([
            Episciences_Review::SETTING_SYSTEM_PAPER_FINAL_DECISION_ALLOW_REVISION => '1',
            Episciences_Review::SETTING_ENCAPSULATE_COPY_EDITORS => '1',
        ]);
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_COPY_EDITOR]);
        $this->paperStatus = Episciences_Paper::STATUS_ACCEPTED_FINAL_VERSION_SUBMITTED_WAITING_FOR_COPY_EDITORS_FORMATTING;
        $this->paperCopyEditorUids = [self::UID];

        $result = $this->dispatch(
            AdministratepaperController::class,
            'acceptedaskauthorvalidation',
            $this->postRequest([
                'acceptedAskAuthorValidationSubject' => 'Validate formatting',
                'acceptedAskAuthorValidationMessage' => 'Please validate.',
            ], true, ['id' => (string)self::DOCID])
        );

        self::assertSame('/administratepaper/view/id/' . self::DOCID, $result->redirectUrl());
        self::assertSame(['Vos modifications ont bien été prises en compte'], $this->flashMessages('success'));
        self::assertSame(Episciences_Paper::STATUS_ACCEPTED_WAITING_FOR_AUTHOR_VALIDATION, (int)$this->db->updates()[0]['values']['STATUS']);
    }

    public function testAcceptedAskAuthorValidationAndCheckActionSaveCommentAndStatusForAllowedRole(): void
    {
        $this->applyJournalSettings([Episciences_Review::SETTING_SYSTEM_PAPER_FINAL_DECISION_ALLOW_REVISION => '1']);
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $this->paperStatus = Episciences_Paper::STATUS_ACCEPTED_FINAL_VERSION_SUBMITTED_WAITING_FOR_COPY_EDITORS_FORMATTING;

        $result = $this->dispatch(
            AdministratepaperController::class,
            'acceptedaskauthorvalidation',
            $this->postRequest([
                'acceptedAskAuthorValidationSubject' => 'Validate formatting',
                'acceptedAskAuthorValidationMessage' => 'Please validate the formatted version.',
            ], true, ['id' => (string)self::DOCID])
        );

        self::assertSame('/administratepaper/view/id/' . self::DOCID, $result->redirectUrl());
        self::assertSame(['Vos modifications ont bien été prises en compte'], $this->flashMessages('success'));
        self::assertSame([], $this->loggedEvents());

        $comments = array_values(array_filter(
            $this->db->inserts(),
            static fn(array $insert): bool => $insert['table'] === T_PAPER_COMMENTS
        ));
        self::assertCount(1, $comments);
        self::assertSame(Episciences_CommentsManager::TYPE_ACCEPTED_ASK_AUTHOR_VALIDATION, (int)$comments[0]['values']['TYPE']);
        self::assertSame(Episciences_Paper::STATUS_ACCEPTED_WAITING_FOR_AUTHOR_VALIDATION, (int)$this->db->updates()[0]['values']['STATUS']);
    }

    public function testWaitingForAuthorSourcesSavesCommentAndUpdatesStatus(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $this->paperStatus = Episciences_Paper::STATUS_ACCEPTED;

        $result = $this->dispatch(
            AdministratepaperController::class,
            'waitingforauthorsources',
            $this->postRequest([
                'authorSourcesRequestSubject' => 'Sources needed',
                'authorSourcesRequestMessage' => 'Please upload your source files.',
            ], true, ['id' => (string)self::DOCID])
        );

        self::assertSame('/administratepaper/view/id/' . self::DOCID, $result->redirectUrl());
        self::assertSame(['Vos modifications ont bien été prises en compte'], $this->flashMessages('success'));
        $logs = array_values(array_filter(
            $this->db->inserts(),
            static fn(array $insert): bool => $insert['table'] === T_LOGS
        ));
        $actions = array_column(array_column($logs, 'values'), 'ACTION');
        self::assertContains(Episciences_Paper_Logger::CODE_STATUS, $actions);
        self::assertSame(Episciences_Paper::STATUS_CE_WAITING_FOR_AUTHOR_SOURCES, (int)$this->db->updates()[0]['values']['STATUS']);
    }

    // ------------------------------------------------------------------
    // viewAction
    // ------------------------------------------------------------------

    public function testViewAnswersUnknownAndOtherJournalPaperIdentically(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $this->paperRvid = null;

        $unknown = $this->dispatch(
            AdministratepaperController::class,
            'view',
            $this->getRequest([], ['id' => (string)self::DOCID])
        );
        $unknownFlash = $this->flashMessages(Ccsd_View_Helper_Message::MSG_WARNING);
        $this->clearFlashMessages();

        $this->paperRvid = self::OTHER_RVID;
        $otherJournal = $this->dispatch(
            AdministratepaperController::class,
            'view',
            $this->getRequest([], ['id' => (string)self::DOCID])
        );

        self::assertSame('/administratepaper/list', $unknown->redirectUrl());
        self::assertSame($unknown->redirectUrl(), $otherJournal->redirectUrl());
        self::assertSame($unknownFlash, $this->flashMessages(Ccsd_View_Helper_Message::MSG_WARNING));
        self::assertSame(
            [
                [AccessLog::NOT_FOUND_MASKED, 'paper_not_in_journal', self::DOCID],
                [AccessLog::NOT_FOUND_MASKED, 'paper_not_in_journal', self::DOCID],
            ],
            $this->loggedEvents('reason', 'docid')
        );
        foreach ($this->paperQueries() as $sql) {
            self::assertMatchesRegularExpression('/\bRVID = ' . RVID . '\b/', $sql);
        }
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function deletedOrRemovedStatuses(): iterable
    {
        yield 'deleted' => [Episciences_Paper::STATUS_DELETED];
        yield 'removed' => [Episciences_Paper::STATUS_REMOVED];
    }

    #[DataProvider('deletedOrRemovedStatuses')]
    public function testViewDoesNotSaveInlineCommentsOrAuthorCommunicationOnDeletedOrRemovedPaper(int $status): void
    {
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_EDITOR], self::EDITOR_UID);
        $this->applyJournalSettings([Episciences_Review::SETTING_AUTHOR_EDITOR_COMMUNICATION => '1']);
        $this->paperStatus = $status;
        $this->paperEditorUids = [self::EDITOR_UID];

        // GET: neither editor_comment_form nor editorToAuthorForm is created
        $getResult = $this->dispatch(
            AdministratepaperController::class,
            'view',
            $this->getRequest([], ['id' => (string)self::DOCID])
        );

        self::assertSame(200, $getResult->statusCode());
        self::assertFalse(isset($getResult->view->editor_comment_form));
        self::assertNull($getResult->view?->editorToAuthorForm);
        self::assertSame([], $getResult->view?->editorReplyForms);

        // POST with a valid form hash: still not processed on deleted or removed paper
        $commentForm = Episciences_CommentsManager::getForm('editor_comment_form_' . self::DOCID);
        $hashElement = $commentForm->getElement('csrf_editor_comment_form_' . self::DOCID);
        $tokenField = [];
        if ($hashElement instanceof \Zend_Form_Element_Hash) {
            $hashElement->initCsrfToken();
            $tokenField = [$hashElement->getName() => (string)$hashElement->getHash()];
        }

        $postResult = $this->dispatch(
            AdministratepaperController::class,
            'view',
            $this->postRequest($tokenField + [
                'postComment' => 'Send',
                'comment' => 'Inline comment on deleted paper',
            ], false, ['id' => (string)self::DOCID])
        );

        self::assertSame(200, $postResult->statusCode());
        self::assertFalse(isset($postResult->view->editor_comment_form));
        $this->assertNothingWritten();
    }

    public function testViewExcludesIneligibleEditorsFromAskOtherEditorsList(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $this->applyJournalSettings([Episciences_Review::SETTING_SYSTEM_IS_COI_ENABLED => '1']);
        $this->withCoAuthorAndConflicts = true;
        $this->givenJournalEditorsFixtures();

        $result = $this->dispatch(
            AdministratepaperController::class,
            'view',
            $this->getRequest([], ['id' => (string)self::DOCID])
        );

        self::assertSame(200, $result->statusCode());
        $offered = $result->view?->other_editors;
        self::assertIsArray($offered);
        self::assertArrayHasKey(self::EDITOR_UID, $offered);
        self::assertArrayNotHasKey(self::AUTHOR_UID, $offered);
        self::assertArrayNotHasKey(self::CO_AUTHOR_UID, $offered);
        self::assertArrayNotHasKey(self::CONFLICTED_UID, $offered);
    }

    // ------------------------------------------------------------------
    // listAction and assignedAction
    // ------------------------------------------------------------------

    public function testListDeniesEncapsulatedEditorWithForbiddenOnXhrAndRedirectOnPage(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_EDITOR]);
        $this->applyJournalSettings([Episciences_Review::SETTING_ENCAPSULATE_EDITORS => '1']);

        $xhr = $this->dispatch(AdministratepaperController::class, 'list', $this->xhrPostRequest());

        self::assertSame(403, $xhr->statusCode());
        self::assertNull($xhr->redirectUrl());
        self::assertSame('', $xhr->body());
        self::assertSame([[AccessLog::HTTP_FORBIDDEN, 'encapsulated_list_access']], $this->loggedEvents('reason'));
        self::assertSame([], $this->paperQueries());

        $page = $this->dispatch(AdministratepaperController::class, 'list', $this->getRequest());

        self::assertSame('/administratepaper/assigned', $page->redirectUrl());
        self::assertSame(
            [
                [AccessLog::HTTP_FORBIDDEN, 'encapsulated_list_access'],
                [AccessLog::ACCESS_REDIRECTED, 'encapsulated_list_access'],
            ],
            $this->loggedEvents('reason')
        );
        self::assertSame([], $this->paperQueries());
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>}>
     */
    public static function malformedDataTableRequests(): iterable
    {
        foreach (['list', 'assigned'] as $action) {
            yield "$action non-array search" => [$action, ['search' => 'foo']];
            yield "$action non-string search[value]" => [$action, ['search' => ['value' => ['x']]]];
            yield "$action zero length" => [$action, ['length' => '0']];
            yield "$action negative length" => [$action, ['length' => '-1']];
            yield "$action float length" => [$action, ['length' => '1.5']];
            yield "$action array length" => [$action, ['length' => ['10']]];
            yield "$action negative start" => [$action, ['start' => '-1']];
            yield "$action float start" => [$action, ['start' => '1.5']];
            yield "$action array start" => [$action, ['start' => ['0']]];
            yield "$action non-array order" => [$action, ['order' => 'asc']];
        }
    }

    /**
     * @param array<string, mixed> $post
     */
    #[DataProvider('malformedDataTableRequests')]
    public function testListAndAssignedRejectMalformedDataTableParametersWithBadRequest(string $action, array $post): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);

        $result = $this->dispatch(AdministratepaperController::class, $action, $this->xhrPostRequest($post));

        self::assertSame(400, $result->statusCode());
        self::assertSame('', $result->body());
        self::assertSame([], $this->paperQueries());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function dataTableListActions(): iterable
    {
        yield 'list' => ['list'];
        yield 'assigned' => ['assigned'];
    }

    #[DataProvider('dataTableListActions')]
    public function testListAndAssignedReturnValidDataTableJsonForWellFormedQuery(string $action): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $this->emptyPaperListQuery = true;

        $result = $this->dispatch(
            AdministratepaperController::class,
            $action,
            $this->xhrPostRequest([
                'draw' => '2',
                'length' => '10',
                'start' => '0',
                'search' => ['value' => 'quantum'],
            ])
        );

        self::assertSame(200, $result->statusCode());
        $json = $result->json();
        self::assertIsArray($json);
        self::assertSame(2, $json['draw']);
        self::assertSame([], $json['data']);
    }

    // ------------------------------------------------------------------
    // Turnitin similarity column (spec §6.5)
    // ------------------------------------------------------------------

    /** @return iterable<string, array{list<string>, string, bool, bool}> */
    public static function similarityColumnRoles(): iterable
    {
        yield 'secretary: shown, sorted by score' => [[Episciences_Acl::ROLE_SECRETARY], 'list', true, true];
        yield 'editor: shown, not sorted by score' => [[Episciences_Acl::ROLE_EDITOR], 'list', true, false];
        // Redirected from the list of all papers to the assigned ones (EditorialScope)
        yield 'copy editor: not shown' => [[Episciences_Acl::ROLE_COPY_EDITOR], 'assigned', false, false];
    }

    /** @param list<string> $roles */
    #[DataProvider('similarityColumnRoles')]
    public function testTheListPagesShowTheSimilarityColumnByRole(array $roles, string $action, bool $shown, bool $sortable): void
    {
        $this->logInAs($roles);
        $this->givenSimilarityServices(true);

        // Both lists render the same view through the same method (showSimilarityColumn())
        $view = $this->dispatch(ServicesStubAdministratepaperController::class, $action, $this->getRequest())->view;

        self::assertSame($shown, $view?->similarityColumn);
        self::assertSame($sortable, $view?->similaritySortable);
    }

    public function testTheSimilarityColumnIsHiddenForAJournalThatNeverUsedTheCheckOrWhenTurnitinFails(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);

        $this->givenSimilarityServices(false);
        self::assertFalse($this->dispatch(ServicesStubAdministratepaperController::class, 'list', $this->getRequest())->view?->similarityColumn);

        ServicesStubAdministratepaperController::$services = null;
        $page = $this->dispatch(ServicesStubAdministratepaperController::class, 'list', $this->getRequest());
        self::assertFalse($page->view?->similarityColumn, 'a failure hides the column, never the list');
    }

    #[DataProvider('dataTableListActions')]
    public function testAForgedSortByScoreIsIgnoredAndKeepsTheDefaultOrder(string $action): void
    {
        $this->logInAs([Episciences_Acl::ROLE_EDITOR]);
        $this->givenSimilarityServices(true);
        $this->emptyPaperListQuery = true;

        $result = $this->dispatch(ServicesStubAdministratepaperController::class, $action, $this->xhrPostRequest([
            'draw' => '1',
            'length' => '10',
            'start' => '0',
            'order' => [['column' => '12', 'dir' => 'desc']],
        ]));

        self::assertSame(200, $result->statusCode());
        foreach ($this->paperQueries() as $sql) {
            self::assertStringNotContainsString('sort_similarity', $sql);
        }
    }

    public function testTheSortByScoreIsAppliedForThoseWhoSeeEveryScore(): void
    {
        // The assigned list of a user without assignments reads no paper: the full list shows the order applied
        $action = 'list';
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $this->givenSimilarityServices(true);
        $this->emptyPaperListQuery = true;

        $this->dispatch(ServicesStubAdministratepaperController::class, $action, $this->xhrPostRequest([
            'draw' => '1',
            'length' => '10',
            'start' => '0',
            'order' => [['column' => '12', 'dir' => 'desc']],
        ]));

        self::assertNotSame([], array_filter($this->paperQueries(), static fn(string $sql): bool => str_contains($sql, 'ORDER BY `sort_similarity`.`sort_score` DESC')));
    }

    private function givenSimilarityServices(bool $journalEnabled): void
    {
        $db = TcaTestDatabase::create();
        $db->insert('REVIEW_SETTING', ['RVID' => RVID, 'SETTING' => JournalSettings::ENABLED, 'VALUE' => $journalEnabled ? '1' : '0']);
        ServicesStubAdministratepaperController::$services = new TcaServices(
            self::tcaConfig(),
            new \Psr\Log\NullLogger(),
            null,
            new RetryPolicy(maxAttempts: 1),
            new ArrayAdapter(0, false),
            $db
        );
    }

    // ------------------------------------------------------------------
    // Fixtures & helpers
    // ------------------------------------------------------------------

    /**
     * @param array<string, string> $settings
     */
    private function applyJournalSettings(array $settings): void
    {
        $this->journalSettings = $settings;
        Zend_Registry::set('reviewSettings', $settings);
        $property = new ReflectionProperty(\Episciences_ReviewsManager::class, '_cache');
        $property->setValue(null, []);
    }

    private function registerDynamicFixtures(): void
    {
        $this->db->respondTo('/FROM `REVIEW` WHERE \\(RVID = ' . RVID . '\\)/', [['RVID' => RVID, 'CODE' => 'unittests', 'NAME' => 'Unit tests', 'STATUS' => 1]]);
        $this->db->respondTo('/FROM `REVIEW_SETTING` WHERE \\(RVID = ' . RVID . '\\)/', fn(): array => array_map(
            static fn(string $setting, string $value): array => ['RVID' => RVID, 'SETTING' => $setting, 'VALUE' => $value],
            array_keys($this->journalSettings),
            array_values($this->journalSettings)
        ));
        $this->db->respondTo('/FROM `REVIEW` WHERE \(CODE = /', [['RVID' => RVID, 'CODE' => 'unittests', 'NAME' => 'Unit tests', 'STATUS' => 1]]);

        $this->db->respondTo('/FROM `PAPERS`/', function (string $sql): array {
            if ($this->paperRvid === null) {
                return [];
            }
            if ($this->emptyPaperListQuery) {
                return str_contains($sql, 'COUNT(') ? [['COUNT(*)' => 0]] : [];
            }
            if (str_contains($sql, 'COUNT(')) {
                return [['COUNT(*)' => 0]];
            }
            if (str_contains($sql, 'DOCID IN')) {
                return [];
            }
            $row = [
                'DOCID' => self::DOCID,
                'PAPERID' => self::DOCID,
                'RVID' => $this->paperRvid,
                'VID' => $this->paperVid,
                'SID' => 0,
                'UID' => self::AUTHOR_UID,
                'STATUS' => $this->paperStatus,
                'VERSION' => 1,
                'IDENTIFIER' => '1234',
                'REPOID' => 1,
                'DOI' => '',
                'FLAG' => 'submitted',
                'WHEN' => '2026-01-01 00:00:00',
                'SUBMISSION_DATE' => '2026-01-01 00:00:00',
                'MODIFICATION_DATE' => '2026-01-01 00:00:00',
                'PUBLICATION_DATE' => null,
                'RECORD' => '<record><metadata><oai_dc:dc xmlns:oai_dc="http://www.openarchives.org/OAI/2.0/oai_dc/" xmlns:dc="http://purl.org/dc/elements/1.1/">'
                    . '<dc:title>Paper title</dc:title><dc:creator>Lovelace, Ada</dc:creator></oai_dc:dc></metadata></record>',
                'XML' => '<record><metadata><oai_dc:dc xmlns:oai_dc="http://www.openarchives.org/OAI/2.0/oai_dc/" xmlns:dc="http://purl.org/dc/elements/1.1/">'
                    . '<dc:title>Paper title</dc:title><dc:creator>Lovelace, Ada</dc:creator></oai_dc:dc></metadata></record>',
            ];
            $scopedRvid = preg_match('/\bRVID = (\d+)/', $sql, $matches) === 1 ? (int)$matches[1] : null;

            return $scopedRvid === null || $scopedRvid === $this->paperRvid ? [$row] : [];
        });

        $this->db->respondTo('/FROM `USER_INVITATION`/', fn(): array => $this->withInvitation ? [[
            'ID' => self::INVITATION_ID,
            'AID' => self::AID,
            'STATUS' => 'pending',
            'SENDER_UID' => 1,
            'SENDING_DATE' => '2026-01-01 00:00:00',
            'EXPIRATION_DATE' => '2026-12-31 00:00:00',
        ]] : []);

        $this->db->respondTo('/FROM `USER_TMP`/', fn(): array => $this->assignmentIsTmp === 1 ? [[
            'ID' => self::TMP_REVIEWER_ID,
            'EMAIL' => 'tmp-reviewer@example.org',
            'FIRSTNAME' => 'Ada',
            'LASTNAME' => 'Lovelace',
            'LANG' => 'en',
        ]] : []);

        $this->db->respondTo('/FROM `' . preg_quote(T_PAPER_CONFLICTS, '/') . '`/', function (string $sql): array {
            if (!$this->withCoAuthorAndConflicts) {
                return [];
            }
            if (str_contains($sql, 'SELECT DISTINCT')) {
                return [['by' => self::CONFLICTED_UID]];
            }

            return [
                ['cid' => 1, 'paper_id' => self::DOCID, 'by' => self::UID, 'answer' => Episciences_Paper_Conflict::AVAILABLE_ANSWER['no'], 'message' => null, 'date' => '2026-01-02 00:00:00', 'SCREEN_NAME' => 'Ada Lovelace'],
                ['cid' => 2, 'paper_id' => self::DOCID, 'by' => self::CONFLICTED_UID, 'answer' => Episciences_Paper_Conflict::AVAILABLE_ANSWER['yes'], 'message' => null, 'date' => '2026-01-02 00:00:00', 'SCREEN_NAME' => 'Ada Lovelace'],
            ];
        });

        $this->db->respondTo('/FROM `' . preg_quote(T_ASSIGNMENTS, '/') . '`/', function (string $sql): array {
            if (str_contains($sql, 'AS `later`')) {
                return $this->reviewerReinvited ? [['1' => '1']] : [];
            }
            if (str_contains($sql, 'WHERE (ID = ')) {
                if ($this->assignmentRvid === null) {
                    return [];
                }

                return [[
                    'ID' => self::AID,
                    'ITEMID' => self::DOCID,
                    'ITEM' => Episciences_User_Assignment::ITEM_PAPER,
                    'UID' => $this->assignmentUid,
                    'TMP_USER' => $this->assignmentIsTmp,
                    'ROLEID' => Episciences_Acl::ROLE_REVIEWER,
                    'STATUS' => Episciences_User_Assignment::STATUS_PENDING,
                    'RVID' => $this->assignmentRvid,
                    'WHEN' => '2026-01-01 00:00:00',
                    'DEADLINE' => '2026-12-31 00:00:00',
                    'INVITATION_ID' => $this->assignmentInvitationId,
                ]];
            }
            if ($this->withCoAuthorAndConflicts && str_contains($sql, "ROLEID = '" . Episciences_Acl::ROLE_CO_AUTHOR . "'")) {
                return [[
                    'ID' => 21,
                    'ITEMID' => self::DOCID,
                    'ITEM' => Episciences_User_Assignment::ITEM_PAPER,
                    'UID' => self::CO_AUTHOR_UID,
                    'TMP_USER' => 0,
                    'ROLEID' => Episciences_Acl::ROLE_CO_AUTHOR,
                    'STATUS' => Episciences_User_Assignment::STATUS_ACTIVE,
                    'RVID' => RVID,
                    'WHEN' => '2026-01-01 00:00:00',
                    'DEADLINE' => null,
                ]];
            }
            if (str_contains($sql, "ROLEID = '" . Episciences_User_Assignment::ROLE_EDITOR . "'") && $this->paperEditorUids !== []) {
                return array_map(static fn(int $uid): array => [
                    'UID' => $uid,
                    'ID' => 70 + $uid,
                    'RVID' => RVID,
                    'ITEMID' => self::DOCID,
                    'ITEM' => Episciences_User_Assignment::ITEM_PAPER,
                    'TMP_USER' => 0,
                    'ROLEID' => Episciences_User_Assignment::ROLE_EDITOR,
                    'STATUS' => Episciences_User_Assignment::STATUS_ACTIVE,
                    'WHEN' => '2026-01-01 00:00:00',
                    'DEADLINE' => null,
                ], $this->paperEditorUids);
            }
            if (str_contains($sql, "ROLEID = '" . Episciences_User_Assignment::ROLE_COPY_EDITOR . "'") && $this->paperCopyEditorUids !== []) {
                return array_map(static fn(int $uid): array => [
                    'UID' => $uid,
                    'ID' => 80 + $uid,
                    'RVID' => RVID,
                    'ITEMID' => self::DOCID,
                    'ITEM' => Episciences_User_Assignment::ITEM_PAPER,
                    'TMP_USER' => 0,
                    'ROLEID' => Episciences_User_Assignment::ROLE_COPY_EDITOR,
                    'STATUS' => Episciences_User_Assignment::STATUS_ACTIVE,
                    'WHEN' => '2026-01-01 00:00:00',
                    'DEADLINE' => null,
                ], $this->paperCopyEditorUids);
            }

            return [];
        });
    }

    private function givenJournalEditorsFixtures(): void
    {
        $this->db->respondTo('/FROM `' . preg_quote(T_USERS, '/') . '` AS `u`/', fn(): array => array_map(
            static fn(int $uid): array => ['UID' => $uid, 'SCREEN_NAME' => 'Ada Lovelace', 'LASTNAME' => 'Lovelace'],
            $this->journalEditorUids
        ));
        $this->db->respondTo('/FROM `' . preg_quote(T_USER_ROLES, '/') . '`/', fn(): array => array_map(
            static fn(int $uid): array => ['UID' => $uid, 'RVID' => RVID, 'ROLEID' => Episciences_Acl::ROLE_EDITOR],
            $this->journalEditorUids
        ));
    }

    private function setUpAccountFixtures(): void
    {
        $uids = [
            self::UID,
            self::AUTHOR_UID,
            self::CO_AUTHOR_UID,
            self::CONFLICTED_UID,
            self::EDITOR_UID,
        ];
        $rows = [];
        $accounts = [];
        foreach ($uids as $uid) {
            $rows[$uid] = [
                'UID' => $uid,
                'uuid' => sprintf('00000000-0000-4000-8000-%012d', $uid),
                'LANGUEID' => 'en',
                'SCREEN_NAME' => 'Ada Lovelace ' . $uid,
                'USERNAME' => 'user' . $uid,
                'EMAIL' => 'user' . $uid . '@example.org',
                'FIRSTNAME' => 'Ada',
                'LASTNAME' => 'Lovelace',
                'IS_VALID' => 1,
            ];
            $accounts[$uid] = [
                'UID' => $uid,
                'USERNAME' => 'user' . $uid,
                'EMAIL' => 'user' . $uid . '@example.org',
                'CIV' => '',
                'FIRSTNAME' => 'Ada',
                'MIDDLENAME' => '',
                'LASTNAME' => 'Lovelace',
                'TIME_REGISTERED' => '2026-01-01 00:00:00',
                'TIME_MODIFIED' => '2026-01-01 00:00:00',
                'VALID' => 1,
            ];
        }

        $this->db->respondTo('/FROM `' . preg_quote(T_USERS, '/') . '` WHERE/', static function (string $sql) use ($rows): array {
            if (preg_match("/UID (?:= (\\d+)|IN \\(([\\d, ']+)\\))/", $sql, $matches) !== 1) {
                return [];
            }
            $ids = preg_split('/\\D+/', ($matches[2] ?? '') !== '' ? $matches[2] : $matches[1], -1, PREG_SPLIT_NO_EMPTY) ?: [];

            return array_values(array_intersect_key($rows, array_flip(array_map('intval', $ids))));
        });

        $casDb = new RecordingDbAdapter();
        $casDb->respondTo('/^DESCRIBE `T_UTILISATEURS`/', array_map(
            static fn(string $column): array => ['Field' => $column, 'Type' => 'varchar(255)', 'Null' => 'YES', 'Key' => $column === 'UID' ? 'PRI' : '', 'Default' => null, 'Extra' => ''],
            ['UID', 'USERNAME', 'EMAIL', 'CIV', 'FIRSTNAME', 'MIDDLENAME', 'LASTNAME', 'TIME_REGISTERED', 'TIME_MODIFIED', 'VALID']
        ));
        $casDb->respondTo('/FROM `T_UTILISATEURS`/', function (string $sql) use ($accounts): array {
            if ($this->casEmailMatchingUids === []) {
                return [];
            }
            $uid = $this->casEmailMatchingUids[0];
            $account = $accounts[$uid] ?? null;
            if ($account === null) {
                return [];
            }
            if (str_contains($sql, 'LIMIT 1')) {
                return $this->casOnlyInactiveMatch ? [] : [$account];
            }

            return [['UID' => $uid]];
        });

        $property = new ReflectionProperty(Ccsd_Db_Adapter_Cas::class, 'cas_adapter');
        $previous = $property->getValue();
        $this->previousCasAdapter = $previous instanceof Zend_Db_Adapter_Abstract ? $previous : null;
        $property->setValue(null, $casDb);
        self::accountCache($accounts);
    }

    /**
     * @param array<int, array<string, mixed>> $accounts
     */
    private static function accountCache(array $accounts): void
    {
        (new ReflectionProperty(Ccsd_User_Models_UserMapper::class, '_cache'))->setValue(null, $accounts);
    }

    /**
     * @return list<string>
     */
    private function paperQueries(): array
    {
        return array_values(array_filter(
            $this->db->selects(),
            static fn(string $sql): bool => str_contains($sql, 'FROM `PAPERS`')
        ));
    }

    private function assertNothingWritten(): void
    {
        self::assertSame([], $this->db->updates());
        self::assertSame([], $this->db->inserts());
        self::assertSame([], $this->db->deletes());
    }

    /**
     * @return list<string>
     */
    private function flashMessages(string $namespace): array
    {
        $flash = Zend_Controller_Action_HelperBroker::getStaticHelper('FlashMessenger');

        return $flash->setNamespace($namespace)->getCurrentMessages();
    }

    private function clearFlashMessages(): void
    {
        $flash = Zend_Controller_Action_HelperBroker::getStaticHelper('FlashMessenger');
        foreach ([Ccsd_View_Helper_Message::MSG_ERROR, Ccsd_View_Helper_Message::MSG_WARNING, 'success'] as $namespace) {
            $flash->setNamespace($namespace)->clearCurrentMessages();
            $flash->setNamespace($namespace)->clearMessages();
        }
    }

    private function ensureDefaultRoutes(): void
    {
        $router = Zend_Controller_Front::getInstance()->getRouter();
        if (!$router->hasRoute('default')) {
            $router->addDefaultRoutes();
        }
    }
}
