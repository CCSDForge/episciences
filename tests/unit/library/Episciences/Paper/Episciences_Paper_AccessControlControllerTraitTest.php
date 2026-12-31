<?php

declare(strict_types=1);

namespace unit\library\Episciences\Paper;

use Episciences\Paper\ManagementRefusal;
use Episciences\Security\AccessLog;
use Episciences\User\SuLogger;
use Episciences_Acl;
use Episciences_Auth;
use Episciences_Paper;
use Episciences_Paper_AccessControlControllerTrait;
use Episciences_Paper_Conflict;
use Episciences_Review;
use Episciences_User;
use Episciences_View_Helper_Url;
use PHPUnit\Framework\TestCase;
use Zend_Db_Adapter_Abstract;
use Zend_Db_Table_Abstract;
use Zend_Session;
use Zend_Session_Namespace;
use Zend_View;
use unit\library\Episciences\Security\SecurityLogCaptureTrait;

require_once dirname(__DIR__, 3) . '/library/Episciences/Security/SecurityLogCaptureTrait.php';

/**
 * Captures the flash messages and redirections issued by the trait instead of
 * performing them, so the access-control outcome can be asserted.
 * Mimics the Zend_Controller_Action_HelperBroker API used by the trait:
 * FlashMessenger / redirector property access and the url() helper call.
 */
final class AccessControlFakeHelperBroker
{
    /** @var string[] */
    public array $messages = [];
    /** @var string[] */
    public array $namespaces = [];
    public ?string $redirectedTo = null;
    /** @var array<string, mixed>|null */
    public ?array $urlParams = null;

    public function __get(string $name): self
    {
        return $this;
    }

    public function setNamespace(string $namespace): self
    {
        $this->namespaces[] = $namespace;
        return $this;
    }

    public function addMessage(string $message): void
    {
        $this->messages[] = $message;
    }

    public function gotoUrl(string $url): void
    {
        $this->redirectedTo = $url;
    }

    /**
     * @param array<string, mixed> $params
     */
    public function url(string $action, string $controller, ?string $module = null, array $params = []): string
    {
        $this->urlParams = $params;
        return '/' . $controller . '/' . $action;
    }
}

/**
 * Minimal host class for the trait, standing in for the controllers
 * (AdministratepaperController / ActivityController) that use it.
 */
final class AccessControlHarness
{
    use Episciences_Paper_AccessControlControllerTrait;

    public const ADMINISTRATE_PAPER_CONTROLLER = 'administratepaper';

    public static bool $conflictDetected = false;

    public object $view;
    public AccessControlFakeHelperBroker $_helper;
    private string $actionName = 'view';

    public function __construct()
    {
        $this->_helper = new AccessControlFakeHelperBroker();
        // Real view for escape(); translation is a passthrough
        $this->view = new class extends Zend_View {
            public function translate(string $message): string
            {
                return $message;
            }
        };
    }

    public function setActionName(string $actionName): void
    {
        $this->actionName = $actionName;
    }

    /**
     * Same as DefaultController::paperLogContext()
     *
     * @return array<string, mixed>
     */
    protected static function paperLogContext(\Episciences_Paper $paper): array
    {
        return ['docid' => $paper->getDocid(), 'paperid' => $paper->getPaperid()];
    }

    public function getRequest(): object
    {
        return new class($this->actionName) {
            public function __construct(private readonly string $actionName)
            {
            }

            public function getActionName(): string
            {
                return $this->actionName;
            }
        };
    }

    /** Same signature as DefaultController::isConflictDetected(), resolved via self:: in the trait */
    public static function isConflictDetected(Episciences_Paper $paper, Episciences_Review $journal = null): bool
    {
        return self::$conflictDetected;
    }

    public function callCheckPermissions(Episciences_Review $review, Episciences_Paper $paper): bool
    {
        return $this->checkPermissions($review, $paper);
    }

    public function callFindManagementRefusal(Episciences_Review $review, Episciences_Paper $paper): ?ManagementRefusal
    {
        return $this->findManagementRefusal($review, $paper);
    }

    public function callRefuseManagement(ManagementRefusal $refusal, Episciences_Paper $paper): string
    {
        return $this->refuseManagement($refusal, $paper, false);
    }

    public function callRedirectIfConflict(Episciences_Paper $paper, Episciences_Review $review): void
    {
        $this->redirectWithFlashMessageIfConflictDetected($paper, $review);
    }

    /**
     * Stands in for Episciences_Controller_Action::url(), which the trait now
     * calls directly (git "fix(routing)": the HelperBroker's url() drops the
     * review-code prefix). Delegates to the fake _helper->url() too, so tests
     * can still assert on the params that were passed in.
     */
    public function url(array $urlOptions = [], $name = null, $reset = false, $encode = true): string
    {
        $params = $urlOptions;
        unset($params['controller'], $params['action']);

        $this->_helper->url((string)($urlOptions['action'] ?? ''), (string)($urlOptions['controller'] ?? ''), null, $params);

        return (new Episciences_View_Helper_Url())->url($urlOptions, $name, $reset, $encode);
    }
}

/**
 * Behavioural tests for the shared "manage this paper" access-control trait.
 *
 * The trait was refactored (cognitive complexity) into smaller private
 * methods; these tests pin down the permission rules so the refactoring - and
 * any future one - cannot silently change who may access or decide on a paper:
 *   - secretary/admin/chief-editor bypass
 *   - editors / copy editors encapsulation (unassigned users are redirected)
 *   - guest editors are always blocked, and per-action settings never
 *     override that denial
 *   - per-action journal settings (accept / publish / refuse / revision),
 *     including the copy-editor exception on author-approved papers
 *   - conflict-of-interest redirections (own submission, declared conflict,
 *     switched-user "su" flows)
 *
 * @covers Episciences_Paper_AccessControlControllerTrait
 */
final class Episciences_Paper_AccessControlControllerTraitTest extends TestCase
{
    use SecurityLogCaptureTrait;

    private const ACCESS_DENIED_MESSAGE = "Vous n'avez pas les droits suffisants pour accéder à cet article";
    private const CONFIRMATION_REQUIRED_MESSAGE = "Vous avez été redirigé, car vous devez confirmer l'absence de conflit d'intérêt pour accéder à cette soumission";

    private AccessControlHarness $harness;

    protected function setUp(): void
    {
        if (!defined('SESSION_NAMESPACE')) {
            define('SESSION_NAMESPACE', 'Episciences_Auth');
        }
        if (!defined('RVID')) {
            define('RVID', 1);
        }

        $this->harness = new AccessControlHarness();
        AccessControlHarness::$conflictDetected = false;
        $this->resetAuthState();
    }

    protected function tearDown(): void
    {
        $this->resetAuthState();
    }

    private function resetAuthState(): void
    {
        Episciences_Auth::getInstance()->clearIdentity();
        $session = new Zend_Session_Namespace(SESSION_NAMESPACE);
        unset($session->realIdentities, $session->photoVersion, $session->checkConflictResponseForSu);
        Episciences_Auth::clearImpersonation();
    }

    /**
     * @param list<string> $roles
     */
    private function createMockUser(int $uid, array $roles = [], ?string $screenName = null): Episciences_User
    {
        $user = $this->createMock(Episciences_User::class);
        $user->method('getUid')->willReturn($uid);
        $user->method('getRoles')->willReturn($roles);
        $user->method('getAllRoles')->willReturn([RVID => $roles]);
        $user->method('getScreenName')->willReturn($screenName ?? 'User ' . $uid);
        return $user;
    }

    /**
     * @param list<string> $roles
     */
    private function loginUser(int $uid, array $roles): void
    {
        Episciences_Auth::getInstance()->getStorage()->write($this->createMockUser($uid, $roles));
    }

    /**
     * @param list<string> $targetRoles
     */
    private function switchUser(int $realUid, int $targetUid, array $targetRoles): void
    {
        $this->loginUser($realUid, []);
        Episciences_Auth::startImpersonation($this->createMockUser($targetUid, $targetRoles));
    }

    /**
     * @param array<string, mixed> $settings settings returned by getSetting(), keyed by setting name
     */
    private function createReview(array $settings = []): Episciences_Review
    {
        $review = $this->createMock(Episciences_Review::class);
        $review->method('getSetting')->willReturnCallback(
            static fn(string $setting) => $settings[$setting] ?? null
        );
        return $review;
    }

    private function createPaper(
        ?int $assignedEditorUid = null,
        ?int $assignedCopyEditorUid = null,
        bool $isApprovedByAuthor = false,
        bool $isOwner = false,
        int $docId = 123,
        string $conflictResponse = Episciences_Paper_Conflict::AVAILABLE_ANSWER['no'],
        bool $isCoAuthor = false
    ): Episciences_Paper {
        $paper = $this->createMock(Episciences_Paper::class);
        $paper->method('getEditor')->willReturnCallback(
            fn(int $uid) => $uid === $assignedEditorUid ? $this->createMockUser($uid) : null
        );
        $paper->method('getCopyEditor')->willReturnCallback(
            fn(int $uid) => $uid === $assignedCopyEditorUid ? $this->createMockUser($uid) : null
        );
        $paper->method('isAssignedEditorOrCopyEditor')->willReturnCallback(
            fn(int $uid) => $uid === $assignedEditorUid || $uid === $assignedCopyEditorUid
        );
        $paper->method('isApprovedByAuthor')->willReturn($isApprovedByAuthor);
        $paper->method('isOwner')->willReturn($isOwner);
        $paper->method('isCoauthor')->willReturn($isCoAuthor);
        $paper->method('isCoAuthorOfAnyVersion')->willReturn($isCoAuthor);
        $paper->method('isOwnerOrCoAuthor')->willReturn($isOwner || $isCoAuthor);
        $paper->method('isOwnerOrCoAuthorOfAnyVersion')->willReturn($isOwner || $isCoAuthor);
        $paper->method('getRvid')->willReturn(RVID);
        $paper->method('getDocid')->willReturn($docId);
        $paper->method('checkConflictResponse')->willReturn($conflictResponse);
        return $paper;
    }

    // =========================================================================
    // checkPermissions(): role-based rules
    // =========================================================================

    public function testSecretaryBypassesAllChecks(): void
    {
        $this->loginUser(42, [Episciences_Acl::ROLE_SECRETARY]);
        // encapsulation on and every decision setting off: a secretary must still pass
        $this->harness->setActionName('accept');

        $allowed = $this->harness->callCheckPermissions(
            $this->createReview(['encapsulateEditors' => 1]),
            $this->createPaper()
        );

        self::assertTrue($allowed);
        self::assertNull($this->harness->_helper->redirectedTo);
    }

    public function testChiefEditorBypassesAllChecks(): void
    {
        $this->loginUser(42, [Episciences_Acl::ROLE_CHIEF_EDITOR]);

        $allowed = $this->harness->callCheckPermissions(
            $this->createReview(['encapsulateEditors' => 1]),
            $this->createPaper()
        );

        self::assertTrue($allowed);
        self::assertNull($this->harness->_helper->redirectedTo);
    }

    public function testUnassignedEditorIsRedirectedWhenEncapsulationIsOn(): void
    {
        $this->loginUser(42, [Episciences_Acl::ROLE_EDITOR]);

        $allowed = $this->harness->callCheckPermissions(
            $this->createReview(['encapsulateEditors' => 1]),
            $this->createPaper()
        );

        self::assertFalse($allowed);
        self::assertSame('/administratepaper/assigned', $this->harness->_helper->redirectedTo);
        self::assertSame([self::ACCESS_DENIED_MESSAGE], $this->harness->_helper->messages);
        self::assertContains('warning', $this->harness->_helper->namespaces);
        self::assertSame([], $this->harness->_helper->urlParams);
        self::assertSame([[AccessLog::ACCESS_REDIRECTED, 'paper_permissions', 123]], $this->loggedEvents('reason', 'docid'));
    }

    public function testAssignedEditorIsNotRedirectedWhenEncapsulationIsOn(): void
    {
        $this->loginUser(42, [Episciences_Acl::ROLE_EDITOR]);

        $allowed = $this->harness->callCheckPermissions(
            $this->createReview(['encapsulateEditors' => 1]),
            $this->createPaper(assignedEditorUid: 42)
        );

        self::assertTrue($allowed);
        self::assertNull($this->harness->_helper->redirectedTo);
    }

    public function testUnassignedEditorIsAllowedWhenEncapsulationIsOff(): void
    {
        $this->loginUser(42, [Episciences_Acl::ROLE_EDITOR]);

        $allowed = $this->harness->callCheckPermissions($this->createReview(), $this->createPaper());

        self::assertTrue($allowed);
        self::assertNull($this->harness->_helper->redirectedTo);
    }

    public function testUnassignedCopyEditorRedirectionCarriesTheCeParam(): void
    {
        $this->loginUser(42, [Episciences_Acl::ROLE_COPY_EDITOR]);

        $allowed = $this->harness->callCheckPermissions(
            $this->createReview(['encapsulateCopyEditors' => 1]),
            $this->createPaper()
        );

        self::assertFalse($allowed);
        // the ce param must actually reach assignedAction() as a query param (git "fix(routing)"),
        // not just be recorded internally: that's how it switches the assigned-list view to copy editor mode
        self::assertSame('/administratepaper/assigned?ce=1', $this->harness->_helper->redirectedTo);
        self::assertSame(['ce' => 1], $this->harness->_helper->urlParams);
    }

    public function testGuestEditorIsRedirectedEvenWhenTheActionSettingWouldAllowIt(): void
    {
        $this->loginUser(42, [Episciences_Acl::ROLE_GUEST_EDITOR]);
        // the per-action check would allow 'accept': the guest-editor denial must win anyway
        $this->harness->setActionName('accept');

        $allowed = $this->harness->callCheckPermissions(
            $this->createReview([Episciences_Review::SETTING_EDITORS_CAN_ACCEPT_PAPERS => 1]),
            $this->createPaper()
        );

        self::assertFalse($allowed);
        self::assertSame([self::ACCESS_DENIED_MESSAGE], $this->harness->_helper->messages);
        // internal marker keys ('isFinal') must never leak into the redirect params
        self::assertSame([], $this->harness->_helper->urlParams);
    }

    public function testGuestEditorKeepsTheGenericMessageOnDeniedActions(): void
    {
        $this->loginUser(42, [Episciences_Acl::ROLE_GUEST_EDITOR]);
        // guest editors are blocked before the per-action checks: the message
        // must stay the generic one, not the accept-specific one
        $this->harness->setActionName('accept');

        $this->harness->callCheckPermissions($this->createReview(), $this->createPaper());

        self::assertSame([self::ACCESS_DENIED_MESSAGE], $this->harness->_helper->messages);
    }

    public function testAssignedGuestEditorIsNotRedirected(): void
    {
        // also covers previous versions: the assignment is resolved on the latest version
        $this->loginUser(42, [Episciences_Acl::ROLE_GUEST_EDITOR, Episciences_Acl::ROLE_REVIEWER, Episciences_Acl::ROLE_AUTHOR]);

        $allowed = $this->harness->callCheckPermissions(
            $this->createReview(),
            $this->createPaper(assignedEditorUid: 42)
        );

        self::assertTrue($allowed);
        self::assertNull($this->harness->_helper->redirectedTo);
    }

    public function testGuestEditorWhoIsAlsoEditorIsNotBlockedByTheGuestRule(): void
    {
        $this->loginUser(42, [Episciences_Acl::ROLE_GUEST_EDITOR, Episciences_Acl::ROLE_EDITOR]);

        $allowed = $this->harness->callCheckPermissions($this->createReview(), $this->createPaper());

        self::assertTrue($allowed);
    }

    // =========================================================================
    // checkPermissions(): per-action journal settings
    // =========================================================================

    /**
     * @dataProvider decisionActions
     */
    public function testDecisionActionIsDeniedWhenTheJournalSettingIsOff(string $action, string $setting, string $expectedMessage): void
    {
        $this->loginUser(42, [Episciences_Acl::ROLE_EDITOR]);
        $this->harness->setActionName($action);

        $allowed = $this->harness->callCheckPermissions(
            $this->createReview([$setting => 0]),
            $this->createPaper(assignedEditorUid: 42)
        );

        self::assertFalse($allowed);
        self::assertSame([$expectedMessage], $this->harness->_helper->messages);
        self::assertSame('/administratepaper/assigned', $this->harness->_helper->redirectedTo);
    }

    /**
     * @dataProvider decisionActions
     */
    public function testDecisionActionIsAllowedWhenTheJournalSettingIsOn(string $action, string $setting): void
    {
        $this->loginUser(42, [Episciences_Acl::ROLE_EDITOR]);
        $this->harness->setActionName($action);

        $allowed = $this->harness->callCheckPermissions(
            $this->createReview([$setting => 1]),
            $this->createPaper(assignedEditorUid: 42)
        );

        self::assertTrue($allowed);
        self::assertNull($this->harness->_helper->redirectedTo);
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function decisionActions(): iterable
    {
        yield 'accept' => [
            'accept',
            Episciences_Review::SETTING_EDITORS_CAN_ACCEPT_PAPERS,
            "Vous n'avez pas les droits suffisants pour accepter cet article",
        ];
        yield 'publish' => [
            'publish',
            Episciences_Review::SETTING_EDITORS_CAN_PUBLISH_PAPERS,
            "Vous n'avez pas les droits suffisants pour publier cet article",
        ];
        yield 'refuse' => [
            'refuse',
            Episciences_Review::SETTING_EDITORS_CAN_REJECT_PAPERS,
            "Vous n'avez pas les droits suffisants pour refuser cet article",
        ];
        yield 'revision' => [
            'revision',
            Episciences_Review::SETTING_EDITORS_CAN_ASK_PAPER_REVISIONS,
            "Vous n'avez pas les droits suffisants pour demander des modifications sur cet article",
        ];
    }

    public function testPublishIsAllowedForTheCopyEditorOfAnAuthorApprovedPaper(): void
    {
        $this->loginUser(42, [Episciences_Acl::ROLE_COPY_EDITOR]);
        $this->harness->setActionName('publish');

        $allowed = $this->harness->callCheckPermissions(
            $this->createReview([Episciences_Review::SETTING_EDITORS_CAN_PUBLISH_PAPERS => 0]),
            $this->createPaper(assignedCopyEditorUid: 42, isApprovedByAuthor: true)
        );

        self::assertTrue($allowed);
        self::assertNull($this->harness->_helper->redirectedTo);
    }

    public function testPublishIsDeniedForTheCopyEditorWhenThePaperIsNotAuthorApproved(): void
    {
        $this->loginUser(42, [Episciences_Acl::ROLE_COPY_EDITOR]);
        $this->harness->setActionName('publish');

        $allowed = $this->harness->callCheckPermissions(
            $this->createReview([Episciences_Review::SETTING_EDITORS_CAN_PUBLISH_PAPERS => 0]),
            $this->createPaper(assignedCopyEditorUid: 42, isApprovedByAuthor: false)
        );

        self::assertFalse($allowed);
        self::assertSame(
            ["Vous n'avez pas les droits suffisants pour publier cet article"],
            $this->harness->_helper->messages
        );
    }

    public function testNonDecisionActionIsNotRestrictedByDecisionSettings(): void
    {
        $this->loginUser(42, [Episciences_Acl::ROLE_EDITOR]);
        $this->harness->setActionName('view');

        $allowed = $this->harness->callCheckPermissions(
            $this->createReview([Episciences_Review::SETTING_EDITORS_CAN_ACCEPT_PAPERS => 0]),
            $this->createPaper(assignedEditorUid: 42)
        );

        self::assertTrue($allowed);
    }

    // =========================================================================
    // redirectWithFlashMessageIfConflictDetected()
    // =========================================================================

    public function testNoRedirectionWhenNotOwnerAndNoConflict(): void
    {
        $this->loginUser(42, [Episciences_Acl::ROLE_EDITOR]);

        $this->harness->callRedirectIfConflict($this->createPaper(), $this->createReview());

        self::assertNull($this->harness->_helper->redirectedTo);
        self::assertSame([], $this->harness->_helper->messages);
        self::assertSame([], $this->loggedEvents('reason', 'docid'));
    }

    public function testOwnerIsRedirectedToThePaperPublicView(): void
    {
        $this->loginUser(42, [Episciences_Acl::ROLE_EDITOR]);

        $this->harness->callRedirectIfConflict(
            $this->createPaper(isOwner: true, docId: 123),
            $this->createReview()
        );

        self::assertSame('/paper/view?id=123', $this->harness->_helper->redirectedTo);
        self::assertSame([[AccessLog::ACCESS_REDIRECTED, 'own_submission', 123]], $this->loggedEvents('reason', 'docid'));
        self::assertCount(1, $this->harness->_helper->messages);
        self::assertStringContainsString('vous-même déposé', $this->harness->_helper->messages[0]);
        self::assertContains('warning', $this->harness->_helper->namespaces);
    }

    /** Even without conflicts of interest enabled in the journal */
    public function testCoAuthorIsRedirectedToThePaperPublicView(): void
    {
        $this->loginUser(42, [Episciences_Acl::ROLE_CHIEF_EDITOR]);

        $this->harness->callRedirectIfConflict($this->createPaper(isCoAuthor: true), $this->createReview());

        self::assertSame('/paper/view?id=123', $this->harness->_helper->redirectedTo);
        self::assertSame([[AccessLog::ACCESS_REDIRECTED, 'co_author', 123]], $this->loggedEvents('reason', 'docid'));
        self::assertSame(
            ['Vous avez été redirigé, car vous ne pouvez pas gérer un article dont vous êtes co-auteur'],
            $this->harness->_helper->messages
        );
    }

    public function testCoAuthorIsRefusedTheManagementActions(): void
    {
        $this->loginUser(42, [Episciences_Acl::ROLE_SECRETARY]);
        $paper = $this->createPaper(isCoAuthor: true);

        $refusal = $this->harness->callFindManagementRefusal($this->createReview(), $paper);

        self::assertSame(ManagementRefusal::OWN_SUBMISSION_OR_CONFLICT, $refusal);
        self::assertSame(
            'Vous ne pouvez pas modifier un article dont vous êtes co-auteur.',
            $this->harness->callRefuseManagement($refusal, $paper)
        );
        self::assertSame([[AccessLog::HTTP_FORBIDDEN, 'co_author', 123]], $this->loggedEvents('reason', 'docid'));
    }

    public function testStaffWhoIsNotAnAuthorIsNotRefused(): void
    {
        $this->loginUser(42, [Episciences_Acl::ROLE_SECRETARY]);

        self::assertNull($this->harness->callFindManagementRefusal($this->createReview(), $this->createPaper()));
    }

    public function testOwnerRedirectionMentionsTheOriginalIdentityWhenSwitched(): void
    {
        $this->switchUser(99, 42, [Episciences_Acl::ROLE_EDITOR]);

        $this->harness->callRedirectIfConflict(
            $this->createPaper(isOwner: true),
            $this->createReview()
        );

        $message = $this->harness->_helper->messages[0];
        self::assertStringContainsString('User 99', $message);
        self::assertStringContainsString('Vous êtes connecté en tant que', $message);
        self::assertStringContainsString('vous-même déposé', $message);
    }

    public function testOwnerRedirectionEscapesScreenNames(): void
    {
        Episciences_Auth::getInstance()->getStorage()->write($this->createMockUser(99, [], '<a href="https://example.org">Real</a>'));
        Episciences_Auth::startImpersonation($this->createMockUser(42, [Episciences_Acl::ROLE_EDITOR], '<b>Target</b>'));

        $this->harness->callRedirectIfConflict(
            $this->createPaper(isOwner: true),
            $this->createReview()
        );

        $message = $this->harness->_helper->messages[0];
        self::assertStringContainsString('&lt;a href=&quot;https://example.org&quot;&gt;Real&lt;/a&gt;', $message);
        self::assertStringContainsString('&lt;b&gt;Target&lt;/b&gt;', $message);
        self::assertStringNotContainsString('<a ', $message);
        // intentional markup is preserved
        self::assertStringContainsString('<br>', $message);
    }

    public function testDeclaredConflictRedirectsToTheCoiReport(): void
    {
        $this->loginUser(42, [Episciences_Acl::ROLE_EDITOR]);
        AccessControlHarness::$conflictDetected = true;

        $this->harness->callRedirectIfConflict(
            $this->createPaper(docId: 123, conflictResponse: Episciences_Paper_Conflict::AVAILABLE_ANSWER['yes']),
            $this->createReview()
        );

        self::assertSame('/coi/report?id=123', $this->harness->_helper->redirectedTo);
        self::assertSame([[AccessLog::ACCESS_REDIRECTED, 'conflict_of_interest', 123]], $this->loggedEvents('reason', 'docid'));
        self::assertSame(
            ["Vous avez été redirigé, car vous avez déclaré un conflit d'intérêts avec cette soumission."],
            $this->harness->_helper->messages
        );
    }

    public function testUnansweredConflictAsksForConfirmation(): void
    {
        $this->loginUser(42, [Episciences_Acl::ROLE_EDITOR]);
        AccessControlHarness::$conflictDetected = true;

        $this->harness->callRedirectIfConflict(
            $this->createPaper(conflictResponse: Episciences_Paper_Conflict::AVAILABLE_ANSWER['later']),
            $this->createReview()
        );

        self::assertSame([self::CONFIRMATION_REQUIRED_MESSAGE], $this->harness->_helper->messages);
    }

    public function testSwitchedUserConflictAnsweredYesMentionsTheSelfReportedConflict(): void
    {
        $this->switchUser(99, 42, [Episciences_Acl::ROLE_EDITOR]);
        AccessControlHarness::$conflictDetected = true;
        $session = new Zend_Session_Namespace(SESSION_NAMESPACE);
        $session->checkConflictResponseForSu = Episciences_Paper_Conflict::AVAILABLE_ANSWER['yes'];

        $this->harness->callRedirectIfConflict($this->createPaper(), $this->createReview());

        $message = $this->harness->_helper->messages[0];
        self::assertStringContainsString('User 99', $message);
        self::assertStringContainsString("Vous avez vous-même signalé un conflit d'intérêts", $message);
        self::assertStringContainsString('Vous êtes connecté en tant que', $message);
        // identity must not be switched back in this flow
        self::assertSame(42, Episciences_Auth::getUid());
    }

    public function testSwitchedUserConflictAnsweredLaterRestoresTheOriginalIdentity(): void
    {
        $this->switchUser(99, 42, [Episciences_Acl::ROLE_EDITOR]);
        AccessControlHarness::$conflictDetected = true;
        $session = new Zend_Session_Namespace(SESSION_NAMESPACE);
        $session->checkConflictResponseForSu = Episciences_Paper_Conflict::AVAILABLE_ANSWER['later'];

        $auditRows = [];
        $previousAdapter = Zend_Db_Table_Abstract::getDefaultAdapter();
        $adapter = $this->createMock(Zend_Db_Adapter_Abstract::class);
        $adapter->method('insert')->willReturnCallback(function (string $table, array $data) use (&$auditRows): int {
            $auditRows[] = $data;
            return 1;
        });
        Zend_Db_Table_Abstract::setDefaultAdapter($adapter);
        // Regenerating the session id is a no-op in unit test mode
        $previousUnitTestEnabled = Zend_Session::$_unitTestEnabled;
        Zend_Session::$_unitTestEnabled = true;

        try {
            $this->harness->callRedirectIfConflict($this->createPaper(), $this->createReview());
        } finally {
            Zend_Db_Table_Abstract::setDefaultAdapter($previousAdapter);
            Zend_Session::$_unitTestEnabled = $previousUnitTestEnabled;
        }

        // the switch back is audited like an explicit unsu
        self::assertCount(1, $auditRows);
        self::assertSame(SuLogger::ACTION_UNSU, $auditRows[0]['action']);
        self::assertSame(SuLogger::REASON_CONFLICT_CONFIRMATION, $auditRows[0]['reason']);
        self::assertSame(99, $auditRows[0]['from_uid']);
        self::assertSame(42, $auditRows[0]['to_uid']);

        $message = $this->harness->_helper->messages[0];
        self::assertStringContainsString('User 99', $message);
        self::assertStringContainsString('Vous êtes maintenant connecté à votre compte', $message);
        self::assertStringContainsString(self::CONFIRMATION_REQUIRED_MESSAGE, $message);
        // logged before the switch back: under the identity that was refused
        $context = $this->securityLogRecords()[0]->context;
        self::assertSame('conflict_of_interest', $context['reason']);
        self::assertSame(42, $context['uid']);
        self::assertSame(99, $context['original_uid']);
        // the original account has been restored so it can confirm the conflict absence
        self::assertSame(99, Episciences_Auth::getUid());
        self::assertFalse(Episciences_Auth::isImpersonating(), 'the switch user state is closed');
    }

    // =========================================================================
    // Usage guards: the controllers must keep delegating to the trait
    // (the calls to its guards are covered by PaperManagementPagesAccessTest)
    // =========================================================================

    /**
     * @return iterable<string, array{class-string}>
     */
    public static function usingControllers(): iterable
    {
        yield 'AdministratepaperController' => [self::loadController('journal', 'AdministratepaperController')];
        yield 'ActivityController' => [self::loadController('journal', 'ActivityController')];
    }

    /**
     * @dataProvider usingControllers
     * @param class-string $controller
     */
    public function testControllerUsesTheTrait(string $controller): void
    {
        self::assertContains(Episciences_Paper_AccessControlControllerTrait::class, class_uses($controller));
    }

    /**
     * A method defined in the using class silently takes precedence over the
     * trait method with the same name: no controller may redefine one of the trait's methods.
     *
     * @dataProvider usingControllers
     * @param class-string $controller
     */
    public function testTraitMethodsAreNotOverriddenByTheControllers(string $controller): void
    {
        $traitFile = (new \ReflectionClass(Episciences_Paper_AccessControlControllerTrait::class))->getFileName();

        foreach (self::traitMethods() as $name) {
            self::assertSame(
                $traitFile,
                (new \ReflectionMethod($controller, $name))->getFileName(),
                "$controller must not redefine the trait method $name()"
            );
        }
    }

    /**
     * The parent controllers must not define the trait's methods either: the trait would silently replace them.
     *
     * @dataProvider parentControllers
     * @param class-string $controller
     */
    public function testTraitMethodsAreNotDefinedByTheParentControllers(string $controller): void
    {
        foreach (self::traitMethods() as $name) {
            self::assertFalse(method_exists($controller, $name), "$controller must not define the trait method $name()");
        }
    }

    /**
     * @return iterable<string, array{class-string}>
     */
    public static function parentControllers(): iterable
    {
        yield 'PaperDefaultController' => [self::loadController('common', 'PaperDefaultController')];
        yield 'DefaultController' => [self::loadController('common', 'DefaultController')];
    }

    /**
     * Methods implemented by the trait (the abstract ones are the ones the controllers must provide).
     *
     * @return list<string>
     */
    private static function traitMethods(): array
    {
        $methods = (new \ReflectionClass(Episciences_Paper_AccessControlControllerTrait::class))->getMethods();
        $names = array_values(array_map(
            static fn(\ReflectionMethod $method): string => $method->getName(),
            array_filter($methods, static fn(\ReflectionMethod $method): bool => !$method->isAbstract())
        ));
        self::assertNotEmpty($names);

        return $names;
    }

    /**
     * @return class-string
     */
    private static function loadController(string $module, string $class): string
    {
        require_once APPLICATION_PATH . '/modules/' . $module . '/controllers/' . $class . '.php';

        return $class;
    }
}
