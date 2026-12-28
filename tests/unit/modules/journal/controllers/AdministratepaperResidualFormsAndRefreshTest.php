<?php

declare(strict_types=1);

namespace unit\modules\journal\controllers;

use AdministratepaperController;
use UserDefaultController;
use Ccsd_Db_Adapter_Cas;
use Ccsd_User_Models_UserMapper;
use Ccsd_View_Helper_Message;
use Episciences\Security\AccessLog;
use Episciences_Acl;
use Episciences_CommentsManager;
use Episciences_Paper;
use Episciences_Paper_Conflict;
use Episciences_Paper_Logger;
use Episciences_Review;
use Episciences_User_Assignment;
use Episciences_User_AssignmentsManager;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionProperty;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use unit\library\Episciences\Security\SecurityLogCaptureTrait;
use unit\modules\ControllerTestCase;
use unit\modules\support\RecordingDbAdapter;
use Zend_Controller_Action_HelperBroker;
use Zend_Controller_Front;
use Zend_Db_Adapter_Abstract;
use Zend_Layout_Controller_Action_Helper_Layout;
use Zend_Controller_Action_Helper_ViewRenderer;
use Zend_Locale;
use Zend_Registry;

require_once dirname(__DIR__, 3) . '/library/Episciences/Security/SecurityLogCaptureTrait.php';

/**
 * Residual paper management forms and position refresh endpoints:
 * refreshallmastervolumes, editorsform, copyeditorsform, displayccsdusers,
 * askothereditors, saverefusedmonitoring and findreviewercandidates.
 */
final class AdministratepaperResidualFormsAndRefreshTest extends ControllerTestCase
{
    use SecurityLogCaptureTrait;

    private const int DOCID = 12;
    private const int OTHER_PAPER_DOCID = 20;
    private const int OWN_OTHER_PAPER_DOCID = 30;
    private const int CONFLICTED_OTHER_PAPER_DOCID = 40;
    private const int UNASSIGNED_PAPER_DOCID = 50;
    private const int OTHER_RVID = 9999;
    private const int AUTHOR_UID = 99;
    private const int CO_AUTHOR_UID = 14;
    private const int CONFLICTED_UID = 15;
    private const int EDITOR_UID = 12;
    private const int VOLUME_EDITOR_UID = 17;
    private const int VOLUME_COPY_EDITOR_UID = 18;
    private const int VID = 30;
    private const int OLD_VID = 32;
    private const int OTHER_JOURNAL_VID = 31;

    private mixed $previousLocale = null;

    /** @var array<string, mixed>|null */
    private ?array $previousReviewSettings = null;

    private ?Zend_Db_Adapter_Abstract $previousCasAdapter = null;

    private ?RecordingDbAdapter $casDb = null;

    /** @var array<int, array<string, mixed>> accounts of the directory, by uid */
    private array $directoryAccounts = [];

    /** @var array{uid: int, status: string}|null invitation to review the paper */
    private ?array $invitation = null;

    /** @var array<string, string> */
    private array $journalSettings = [];

    private ?int $paperRvid = RVID;

    private int $paperStatus = Episciences_Paper::STATUS_BEING_REVIEWED;

    private int $paperVid = 0;

    /** @var list<int> */
    private array $assignedPaperIds = [self::DOCID, self::OTHER_PAPER_DOCID];

    /** @var list<int> */
    private array $paperEditorUids = [];

    /** @var list<int> */
    private array $paperCopyEditorUids = [];

    private bool $withCoAuthorAndConflicts = false;

    private bool $withVolumeAssignments = false;

    private bool $withVolumeRefresh = false;

    /** @var list<int> */
    private array $journalEditorUids = [self::EDITOR_UID, self::AUTHOR_UID, self::CO_AUTHOR_UID, self::CONFLICTED_UID];

    #[\Override]
    public static function setUpBeforeClass(): void
    {
        self::loadController('journal', 'AdministratepaperController');
        self::loadController('common', 'UserDefaultController');
    }

    #[\Override]
    protected function setUp(): void
    {
        $registry = Zend_Registry::getInstance();
        $this->previousLocale = $registry->isRegistered('Zend_Locale') ? $registry->get('Zend_Locale') : null;
        $registry->set('Zend_Locale', new Zend_Locale('en_US'));
        $this->previousReviewSettings = $registry->isRegistered('reviewSettings') ? $registry->get('reviewSettings') : null;
        $registry->set('reviewSettings', []);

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
    // refreshallmastervolumes
    // ------------------------------------------------------------------

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function invalidVolumeRefreshPayloads(): iterable
    {
        yield 'negative vid' => [['docid' => (string)self::DOCID, 'vid' => '-1', 'old_vid' => '0']];
        yield 'non numeric vid' => [['docid' => (string)self::DOCID, 'vid' => 'abc', 'old_vid' => '0']];
        yield 'array vid' => [['docid' => (string)self::DOCID, 'vid' => [self::VID], 'old_vid' => '0']];
        yield 'negative old_vid' => [['docid' => (string)self::DOCID, 'vid' => '0', 'old_vid' => '-2']];
        yield 'array old_vid' => [['docid' => (string)self::DOCID, 'vid' => '0', 'old_vid' => [self::OLD_VID]]];
        yield 'array referer' => [['docid' => (string)self::DOCID, 'vid' => '0', 'old_vid' => '0', 'referer' => ['list']]];
    }

    /**
     * @param array<string, mixed> $post
     */
    #[DataProvider('invalidVolumeRefreshPayloads')]
    public function testRefreshAllMasterVolumesRejectsMalformedInputsWithBadRequest(array $post): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);

        $result = $this->dispatch(AdministratepaperController::class, 'refreshallmastervolumes', $this->xhrPostRequest($post));

        self::assertSame(400, $result->statusCode());
        self::assertSame('', $result->body());
        self::assertSame([], $this->volumeQueries());
        $this->assertNothingWritten();
    }

    /**
     * @return iterable<string, array{list<string>, array<string, string>, bool}>
     */
    public static function encapsulatedVolumeViewers(): iterable
    {
        yield 'encapsulated editor' => [
            [Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_EDITOR],
            [Episciences_Review::SETTING_ENCAPSULATE_EDITORS => '1'],
            false,
        ];
        yield 'encapsulated copy editor' => [
            [Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_COPY_EDITOR],
            [Episciences_Review::SETTING_ENCAPSULATE_COPY_EDITORS => '1'],
            true,
        ];
        yield 'guest editor alone' => [
            [Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_GUEST_EDITOR],
            [],
            false,
        ];
    }

    /**
     * @param list<string> $roles
     * @param array<string, string> $settings
     */
    #[DataProvider('encapsulatedVolumeViewers')]
    public function testRefreshAllMasterVolumesShowsOnlyAssignedPapersToRestrictedViewers(
        array $roles,
        array $settings,
        bool $assignedAsCopyEditor
    ): void {
        $this->logInAs($roles);
        $this->applyJournalSettings($settings);
        $this->paperVid = self::VID;
        $this->withVolumeRefresh = true;
        if ($assignedAsCopyEditor) {
            $this->paperCopyEditorUids = [self::UID];
        } else {
            $this->paperEditorUids = [self::UID];
        }

        $result = $this->dispatch(
            AdministratepaperController::class,
            'refreshallmastervolumes',
            $this->xhrPostRequest(['docid' => (string)self::DOCID, 'vid' => (string)self::VID, 'old_vid' => (string)self::OLD_VID])
        );

        self::assertSame(200, $result->statusCode());
        $decoded = $result->json();
        self::assertIsArray($decoded);
        $keys = array_map('intval', array_keys($decoded));
        sort($keys);
        self::assertSame([self::DOCID, self::OTHER_PAPER_DOCID], $keys);
        self::assertArrayNotHasKey((string)self::UNASSIGNED_PAPER_DOCID, $decoded);
        $this->assertRvidScopedVolumeAndAssignmentQueries();
    }

    public function testRefreshAllMasterVolumesExcludesOwnAndConflictedPapersForSecretary(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $this->applyJournalSettings([Episciences_Review::SETTING_SYSTEM_IS_COI_ENABLED => '1']);
        $this->paperVid = self::VID;
        $this->withVolumeRefresh = true;

        $result = $this->dispatch(
            AdministratepaperController::class,
            'refreshallmastervolumes',
            $this->xhrPostRequest(['docid' => (string)self::DOCID, 'vid' => (string)self::VID, 'old_vid' => (string)self::OLD_VID])
        );

        self::assertSame(200, $result->statusCode());
        $decoded = $result->json();
        self::assertIsArray($decoded);
        $keys = array_map('intval', array_keys($decoded));
        sort($keys);
        // Secretary sees assigned + unassigned papers, excluding own and conflicted papers
        self::assertSame([self::DOCID, self::OTHER_PAPER_DOCID, self::UNASSIGNED_PAPER_DOCID], $keys);
        self::assertArrayNotHasKey((string)self::OWN_OTHER_PAPER_DOCID, $decoded);
        self::assertArrayNotHasKey((string)self::CONFLICTED_OTHER_PAPER_DOCID, $decoded);
    }

    public function testRefreshAllMasterVolumesRendersNoneWhenMasterVolumeIsUnset(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $this->withVolumeRefresh = true;

        $result = $this->dispatch(
            AdministratepaperController::class,
            'refreshallmastervolumes',
            $this->xhrPostRequest(['docid' => (string)self::DOCID, 'vid' => '0', 'old_vid' => ''])
        );

        self::assertSame(200, $result->statusCode());
        self::assertSame([(string)self::DOCID => 'aucun'], $result->json());
        self::assertSame([], $this->volumeQueries());
    }

    public function testRefreshAllMasterVolumesRefusesOtherJournalAndConflictedDocid(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $this->paperRvid = self::OTHER_RVID;

        $otherJournal = $this->dispatch(
            AdministratepaperController::class,
            'refreshallmastervolumes',
            $this->xhrPostRequest(['docid' => (string)self::DOCID, 'vid' => (string)self::VID, 'old_vid' => '0'])
        );
        self::assertSame(404, $otherJournal->statusCode());
        self::assertSame([[AccessLog::NOT_FOUND_MASKED, 'paper_not_in_journal', self::DOCID]], $this->loggedEvents('reason', 'docid'));

        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_EDITOR], self::CONFLICTED_UID);
        $this->applyJournalSettings([Episciences_Review::SETTING_SYSTEM_IS_COI_ENABLED => '1']);
        $this->paperRvid = RVID;
        $this->withCoAuthorAndConflicts = true;

        $conflicted = $this->dispatch(
            AdministratepaperController::class,
            'refreshallmastervolumes',
            $this->xhrPostRequest(['docid' => (string)self::DOCID, 'vid' => (string)self::VID, 'old_vid' => '0'])
        );
        self::assertSame(403, $conflicted->statusCode());
    }

    public function testRefreshAllMasterVolumesKeepsCurrentMultiVersionPaperAndHidesOwnAssignedForEncapsulatedEditor(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_EDITOR]);
        $this->applyJournalSettings([
            Episciences_Review::SETTING_ENCAPSULATE_EDITORS => '1',
            Episciences_Review::SETTING_SYSTEM_IS_COI_ENABLED => '1',
        ]);
        $this->paperVid = self::VID;
        $this->paperEditorUids = [self::UID];
        $this->assignedPaperIds = [self::DOCID, self::OWN_OTHER_PAPER_DOCID, self::CONFLICTED_OTHER_PAPER_DOCID];
        $this->withVolumeRefresh = true;

        $result = $this->dispatch(
            AdministratepaperController::class,
            'refreshallmastervolumes',
            $this->xhrPostRequest(['docid' => (string)self::DOCID, 'vid' => (string)self::VID, 'old_vid' => (string)self::OLD_VID])
        );

        self::assertSame(200, $result->statusCode());
        $decoded = $result->json();
        self::assertIsArray($decoded);
        // Only current paper is kept; assigned own and assigned conflicted papers stay hidden
        self::assertSame([self::DOCID], array_map('intval', array_keys($decoded)));
    }

    // ------------------------------------------------------------------
    // editorsform and copyeditorsform
    // ------------------------------------------------------------------

    /**
     * @return iterable<string, array{string, mixed}>
     */
    public static function malformedVolumeIdsForAssignmentForms(): iterable
    {
        foreach (['editorsform', 'copyeditorsform'] as $action) {
            yield "$action negative vid" => [$action, '-1'];
            yield "$action non numeric vid" => [$action, 'abc'];
            yield "$action array vid" => [$action, [self::VID]];
        }
    }

    #[DataProvider('malformedVolumeIdsForAssignmentForms')]
    public function testAssignmentFormsRejectMalformedVolumeIdWithBadRequest(string $action, mixed $vid): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);

        $result = $this->dispatch(
            AdministratepaperController::class,
            $action,
            $this->xhrPostRequest(['docid' => (string)self::DOCID, 'vid' => $vid])
        );

        self::assertSame(400, $result->statusCode());
        self::assertSame('', $result->body());
        self::assertFalse(self::layoutHelper()->getLayoutInstance()->isEnabled());
        self::assertTrue(self::viewRenderer()->getNoRender());
        self::assertSame([], $this->volumeQueries());
        $this->assertNothingWritten();
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function missingOrOtherJournalVolumeIds(): iterable
    {
        foreach (['editorsform', 'copyeditorsform'] as $action) {
            yield "$action other journal volume" => [$action, self::OTHER_JOURNAL_VID];
            yield "$action unknown volume" => [$action, 404404];
        }
    }

    #[DataProvider('missingOrOtherJournalVolumeIds')]
    public function testAssignmentFormsMaskUnknownAndOtherJournalVolumeAsNotFound(string $action, int $vid): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);

        $result = $this->dispatch(
            AdministratepaperController::class,
            $action,
            $this->xhrPostRequest(['docid' => (string)self::DOCID, 'vid' => (string)$vid])
        );

        self::assertSame(404, $result->statusCode());
        self::assertSame('', $result->body());
        self::assertFalse(self::layoutHelper()->getLayoutInstance()->isEnabled());
        self::assertTrue(self::viewRenderer()->getNoRender());
        self::assertSame(
            [[AccessLog::NOT_FOUND_MASKED, 'volume_not_in_journal', self::DOCID, $vid]],
            $this->loggedEvents('reason', 'docid', 'vid')
        );
        foreach ($this->volumeQueries() as $sql) {
            self::assertMatchesRegularExpression('/\bRVID = ' . RVID . '\b/', $sql);
        }
        $this->assertNothingWritten();
    }

    /**
     * @return iterable<string, array{string, ?string}>
     */
    public static function emptyVolumeValues(): iterable
    {
        foreach (['editorsform', 'copyeditorsform'] as $action) {
            yield "$action omitted" => [$action, null];
            yield "$action empty string" => [$action, ''];
            yield "$action zero" => [$action, '0'];
        }
    }

    #[DataProvider('emptyVolumeValues')]
    public function testAssignmentFormsAcceptEmptyVolumeWithoutVolumeLookup(string $action, ?string $vid): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);

        $post = ['docid' => (string)self::DOCID];
        if ($vid !== null) {
            $post['vid'] = $vid;
        }

        $result = $this->dispatch(AdministratepaperController::class, $action, $this->xhrPostRequest($post));

        self::assertSame(200, $result->statusCode());
        self::assertSame([], $this->volumeQueries());
        self::assertSame([], $this->loggedEvents());
    }

    public function testAssignmentFormsIncludeJournalVolumeEditorsAndCopyEditors(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $this->withVolumeAssignments = true;
        $this->givenJournalEditorsFixtures();

        $editorsResult = $this->dispatch(
            AdministratepaperController::class,
            'editorsform',
            $this->xhrPostRequest(['docid' => (string)self::DOCID, 'vid' => (string)self::VID])
        );
        self::assertSame(200, $editorsResult->statusCode());
        self::assertIsArray($editorsResult->view?->editors);
        self::assertArrayHasKey(self::VOLUME_EDITOR_UID, $editorsResult->view->editors);

        $copyEditorsResult = $this->dispatch(
            AdministratepaperController::class,
            'copyeditorsform',
            $this->xhrPostRequest(['docid' => (string)self::DOCID, 'vid' => (string)self::VID])
        );
        self::assertSame(200, $copyEditorsResult->statusCode());
        self::assertIsArray($copyEditorsResult->view?->copyEditors);
        self::assertSame([], $this->loggedEvents());
    }

    // ------------------------------------------------------------------
    // displayccsdusers
    // ------------------------------------------------------------------

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function malformedAccountSearches(): iterable
    {
        yield 'array email' => [['email' => ['user12@example.org'], 'user_lang' => 'en']];
        yield 'array lastname' => [['lastname' => ['Lovelace'], 'user_lang' => 'en']];
        yield 'array user_lang' => [['lastname' => 'Lovelace', 'user_lang' => ['en']]];
        yield 'no criterion' => [['user_lang' => 'en']];
        yield 'blank criteria' => [['email' => ' ', 'lastname' => ' ', 'user_lang' => 'en']];
        yield 'not an e-mail address' => [['email' => 'lovelace', 'user_lang' => 'en']];
        yield 'too long last name' => [['lastname' => str_repeat('a', 255), 'user_lang' => 'en']];
    }

    /**
     * @param array<string, mixed> $post
     */
    #[DataProvider('malformedAccountSearches')]
    public function testDisplayCcsdUsersRejectsMalformedSearchesWithBadRequest(array $post): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);

        $result = $this->dispatch(
            AdministratepaperController::class,
            'displayccsdusers',
            $this->xhrPostRequest(['paper_id' => (string)self::DOCID] + $post)
        );

        self::assertSame(400, $result->statusCode());
        self::assertSame('', $result->body());
        self::assertSame([], $this->directoryQueries());
        $this->assertNothingWritten();
    }

    public function testDisplayCcsdUsersAnswersNothingOutsideAScript(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);

        $result = $this->dispatch(
            AdministratepaperController::class,
            'displayccsdusers',
            $this->postRequest(['paper_id' => (string)self::DOCID, 'email' => 'user12@example.org'])
        );

        self::assertSame('', $result->body());
        self::assertSame([], $this->directoryQueries());
    }

    public function testDisplayCcsdUsersOffersTheAccountsOfAnEmailAddressWithTheirDisplayedDetailsOnly(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);

        $answer = $this->searchAccounts(['email' => 'user' . self::EDITOR_UID . '@example.org']);

        self::assertSame(['found', 'html'], array_keys($answer));
        self::assertTrue($answer['found']);
        self::assertStringContainsString('ccsduser_' . self::EDITOR_UID, $answer['html']);
        self::assertStringContainsString('user' . self::EDITOR_UID . '@example.org', $answer['html']);
        self::assertStringNotContainsString('2026-01-01', $answer['html'], 'account dates are not sent');
        self::assertStringContainsString('<th scope="col">', $answer['html']);
        self::assertStringContainsString('tabindex="0"', $answer['html'], 'the rows are reachable with the keyboard');
    }

    public function testDisplayCcsdUsersEscapesTheNamesOfTheAccounts(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $this->directoryAccounts[self::EDITOR_UID]['LASTNAME'] = '<b>Doe</b>';

        $answer = $this->searchAccounts(['lastname' => '<b>Doe</b>']);

        self::assertStringNotContainsString('<b>Doe', $answer['html']);
        self::assertStringContainsString('&lt;b&gt;Doe&lt;/b&gt;', $answer['html']);
    }

    public function testDisplayCcsdUsersFindsNoAccountForAnUnknownAddress(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);

        $answer = $this->searchAccounts(['email' => 'nobody@example.org']);

        self::assertFalse($answer['found']);
        self::assertStringNotContainsString('ccsduser_', $answer['html']);
    }

    public function testDisplayCcsdUsersFindsNoAccountForTheAddressOfAnAccountNotActivatedYet(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $this->directoryAccounts[self::EDITOR_UID]['VALID'] = 0;

        $answer = $this->searchAccounts(['email' => 'user' . self::EDITOR_UID . '@example.org']);

        self::assertFalse($answer['found'], 'a new temporary account can be invited');
        self::assertStringNotContainsString('ccsduser_', $answer['html']);
    }

    public function testDisplayCcsdUsersReportsTheAddressOfAnIneligibleAccountNotActivatedYet(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $this->withCoAuthorAndConflicts = true;
        $criterion = ['email' => 'user' . self::CO_AUTHOR_UID . '@example.org'];
        $active = $this->searchAccountsResponse($criterion);
        $this->directoryAccounts[self::CO_AUTHOR_UID]['VALID'] = 0;

        $notActivated = $this->searchAccountsResponse($criterion);

        self::assertTrue($this->decodedAnswer($notActivated)['found'], 'refused before the mail is written');
        self::assertStringContainsString('Cette personne ne peut pas être invitée à relire cet article.', $this->decodedAnswer($notActivated)['html']);
        self::assertSame($active, $notActivated, 'the answer does not tell whether the account is activated');
    }

    public function testDisplayCcsdUsersDoesNotSendTheAuthorOfThePaper(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);

        $response = $this->searchAccountsResponse(['email' => 'user' . self::AUTHOR_UID . '@example.org']);
        $answer = $this->decodedAnswer($response);

        self::assertTrue($answer['found'], 'an account exists for the address: no new temporary account');
        self::assertStringContainsString('Cet article ne peut pas être relu par son auteur', $answer['html']);
        self::assertStringNotContainsString('user' . self::AUTHOR_UID, $response);
    }

    public function testDisplayCcsdUsersDoesNotSendACoAuthorOfThePaper(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $this->withCoAuthorAndConflicts = true;
        $this->directoryAccounts = [self::CO_AUTHOR_UID => $this->directoryAccounts[self::CO_AUTHOR_UID]];

        $response = $this->searchAccountsResponse(['lastname' => 'Lovelace']);
        $answer = $this->decodedAnswer($response);

        self::assertTrue($answer['found']);
        self::assertStringContainsString('Cette personne ne peut pas être invitée à relire cet article.', $answer['html']);
        self::assertStringNotContainsString('user' . self::CO_AUTHOR_UID, $response);
    }

    public function testDisplayCcsdUsersDoesNotSendAUserWithADeclaredConflictWhenConflictsAreHandled(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $this->applyJournalSettings([Episciences_Review::SETTING_SYSTEM_IS_COI_ENABLED => '1']);
        $this->withCoAuthorAndConflicts = true;

        $response = $this->searchAccountsResponse(['email' => 'user' . self::CONFLICTED_UID . '@example.org']);

        self::assertStringNotContainsString('user' . self::CONFLICTED_UID, $response);
        self::assertStringContainsString('Cette personne ne peut pas être invitée à relire cet article.', $this->decodedAnswer($response)['html']);
    }

    public function testDisplayCcsdUsersOffersAUserWithADeclaredConflictWhenConflictsAreNotHandled(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $this->withCoAuthorAndConflicts = true;

        $answer = $this->searchAccounts(['email' => 'user' . self::CONFLICTED_UID . '@example.org']);

        self::assertStringContainsString('ccsduser_' . self::CONFLICTED_UID, $answer['html']);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function ongoingInvitationStatuses(): iterable
    {
        yield 'pending invitation' => [Episciences_User_Assignment::STATUS_PENDING, 'a name search explains the homonym'];
        yield 'accepted invitation' => [Episciences_User_Assignment::STATUS_ACTIVE, 'a name search explains the homonym'];
    }

    #[DataProvider('ongoingInvitationStatuses')]
    public function testDisplayCcsdUsersDoesNotSendAReviewerAlreadyInvited(string $status): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $this->invitation = ['uid' => self::EDITOR_UID, 'status' => $status];
        $this->directoryAccounts = [self::EDITOR_UID => $this->directoryAccounts[self::EDITOR_UID]];

        $response = $this->searchAccountsResponse(['lastname' => 'Lovelace']);
        $answer = $this->decodedAnswer($response);

        self::assertTrue($answer['found']);
        self::assertStringContainsString('Une invitation de relecture a été envoyée à cet utilisateur', $answer['html']);
        self::assertStringContainsString('même nom et même prénom', $answer['html']);
        self::assertStringNotContainsString('user' . self::EDITOR_UID, $response);
    }

    public function testDisplayCcsdUsersKeepsTheOfferedAccountsOfAMixedSearch(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $this->withCoAuthorAndConflicts = true;

        $response = $this->searchAccountsResponse(['lastname' => 'Lovelace']);

        self::assertStringContainsString('ccsduser_' . self::EDITOR_UID, $response);
        self::assertStringNotContainsString('user' . self::AUTHOR_UID . '@', $response);
        self::assertStringNotContainsString('user' . self::CO_AUTHOR_UID . '@', $response);
    }

    public function testDisplayCcsdUsersRefusesOtherJournalAndConflictedPaperWithoutReadingTheDirectory(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $this->paperRvid = self::OTHER_RVID;

        $otherJournal = $this->dispatch(
            AdministratepaperController::class,
            'displayccsdusers',
            $this->xhrPostRequest(['paper_id' => (string)self::DOCID, 'email' => 'user12@example.org', 'user_lang' => 'en'])
        );
        self::assertSame(404, $otherJournal->statusCode());
        self::assertSame('', $otherJournal->body());
        self::assertSame([[AccessLog::NOT_FOUND_MASKED, 'paper_not_in_journal', self::DOCID]], $this->loggedEvents('reason', 'docid'));

        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_EDITOR], self::CONFLICTED_UID);
        $this->applyJournalSettings([Episciences_Review::SETTING_SYSTEM_IS_COI_ENABLED => '1']);
        $this->paperRvid = RVID;
        $this->withCoAuthorAndConflicts = true;

        $conflicted = $this->dispatch(
            AdministratepaperController::class,
            'displayccsdusers',
            $this->xhrPostRequest(['paper_id' => (string)self::DOCID, 'email' => 'user12@example.org', 'user_lang' => 'en'])
        );
        self::assertSame(403, $conflicted->statusCode());
        self::assertSame('', $conflicted->body());
        self::assertSame([], $this->directoryQueries());
    }

    // ------------------------------------------------------------------
    // findreviewercandidates
    // ------------------------------------------------------------------

    public function testAccountSuggestionsOfThePaperLeaveOutTheAccountsThatMayNotBeInvited(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $this->withCoAuthorAndConflicts = true;
        $this->invitation = ['uid' => self::VOLUME_EDITOR_UID, 'status' => Episciences_User_Assignment::STATUS_PENDING];

        $suggested = $this->suggestedAccounts(['term' => 'Lovelace', 'paper_id' => (string)self::DOCID]);

        self::assertNotContains(self::AUTHOR_UID, $suggested);
        self::assertNotContains(self::CO_AUTHOR_UID, $suggested);
        self::assertNotContains(self::VOLUME_EDITOR_UID, $suggested, 'already invited');
        self::assertContains(self::EDITOR_UID, $suggested);
    }

    public function testAccountSuggestionsNeedTwoCharacters(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);

        self::assertSame([], $this->suggestedAccounts(['term' => ' L ', 'paper_id' => (string)self::DOCID]));
        self::assertSame([], $this->directoryQueries());
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function malformedSuggestionTerms(): iterable
    {
        yield 'no term' => [null];
        yield 'array term' => [['Lovelace']];
        yield 'too long term' => [str_repeat('a', 255)];
    }

    #[DataProvider('malformedSuggestionTerms')]
    public function testAccountSuggestionsOfAMalformedTermAreRefused(mixed $term): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $query = ['paper_id' => (string)self::DOCID];
        if ($term !== null) {
            $query['term'] = $term;
        }

        $result = $this->dispatch(AdministratepaperController::class, 'findreviewercandidates', $this->xhrGetRequest($query));

        self::assertSame(400, $result->statusCode());
        self::assertSame('', $result->body());
        self::assertSame([], $this->directoryQueries());
    }

    public function testAccountSuggestionsOfTheUserFormsAreUnchanged(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);

        $suggested = $this->suggestedAccounts(['term' => 'Lovelace', 'ignore_list' => [(string)self::EDITOR_UID]], UserDefaultController::class, 'findcasusers');

        self::assertContains(self::AUTHOR_UID, $suggested);
        self::assertNotContains(self::EDITOR_UID, $suggested);
    }

    public function testAccountSuggestionsKeepTheFieldsOfTheInvitationForm(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);

        $result = $this->dispatch(
            AdministratepaperController::class,
            'findreviewercandidates',
            $this->xhrGetRequest(['term' => 'Lovelace', 'paper_id' => (string)self::DOCID])
        );

        $suggestions = $result->json();
        self::assertIsArray($suggestions);
        self::assertNotSame([], $suggestions);
        foreach ($suggestions as $suggestion) {
            self::assertIsArray($suggestion);
            self::assertSame(['id', 'email', 'user_name', 'full_name', 'label', 'locale'], array_keys($suggestion));
        }
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function malformedSuggestionPaperIds(): iterable
    {
        yield 'negative id' => ['-1'];
        yield 'text' => ['abc'];
        yield 'array' => [[(string)self::DOCID]];
    }

    #[DataProvider('malformedSuggestionPaperIds')]
    public function testAccountSuggestionsOfAMalformedPaperIdAreRefused(mixed $paperId): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);

        $result = $this->dispatch(
            AdministratepaperController::class,
            'findreviewercandidates',
            $this->xhrGetRequest(['term' => 'Lovelace', 'paper_id' => $paperId])
        );

        self::assertSame(404, $result->statusCode());
        self::assertSame('', $result->body());
        self::assertSame([], $this->directoryQueries());
    }

    public function testAccountSuggestionsOfAPaperOfAnotherJournalOrInConflictAreRefused(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $this->paperRvid = self::OTHER_RVID;

        $otherJournal = $this->dispatch(
            AdministratepaperController::class,
            'findreviewercandidates',
            $this->xhrGetRequest(['term' => 'Lovelace', 'paper_id' => (string)self::DOCID])
        );
        self::assertSame(404, $otherJournal->statusCode());
        self::assertSame('', $otherJournal->body());
        self::assertSame([[AccessLog::NOT_FOUND_MASKED, 'paper_not_in_journal', self::DOCID]], $this->loggedEvents('reason', 'docid'));

        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_EDITOR], self::CONFLICTED_UID);
        $this->applyJournalSettings([Episciences_Review::SETTING_SYSTEM_IS_COI_ENABLED => '1']);
        $this->paperRvid = RVID;
        $this->withCoAuthorAndConflicts = true;

        $conflicted = $this->dispatch(
            AdministratepaperController::class,
            'findreviewercandidates',
            $this->xhrGetRequest(['term' => 'Lovelace', 'paper_id' => (string)self::DOCID])
        );
        self::assertSame(403, $conflicted->statusCode());
        self::assertSame('', $conflicted->body());
        self::assertSame([], $this->directoryQueries());
    }

    /**
     * @param array<string, mixed> $query
     */
    private function xhrGetRequest(array $query): \Zend_Controller_Request_HttpTestCase
    {
        $request = $this->getRequest($query);
        $request->setHeader('X-Requested-With', 'XMLHttpRequest');

        return $request;
    }

    /**
     * @param array<string, mixed> $query
     * @return list<int> suggested account ids
     */
    private function suggestedAccounts(array $query, string $controller = AdministratepaperController::class, string $action = 'findreviewercandidates'): array
    {
        $result = $this->dispatch($controller, $action, $this->xhrGetRequest($query));
        self::assertSame(200, $result->statusCode());
        $suggestions = $result->json();
        self::assertIsArray($suggestions);

        return array_map(static fn(array $suggestion): int => $suggestion['id'], $suggestions);
    }

    /**
     * @param array<string, string> $criterion
     * @return array{found: bool, html: string}
     */
    private function searchAccounts(array $criterion): array
    {
        return $this->decodedAnswer($this->searchAccountsResponse($criterion));
    }

    /**
     * @param array<string, string> $criterion
     */
    private function searchAccountsResponse(array $criterion): string
    {
        $result = $this->dispatch(
            AdministratepaperController::class,
            'displayccsdusers',
            $this->xhrPostRequest(['paper_id' => (string)self::DOCID, 'user_lang' => 'en'] + $criterion)
        );
        self::assertSame(200, $result->statusCode());

        return $result->body();
    }

    /**
     * @return array{found: bool, html: string}
     */
    private function decodedAnswer(string $response): array
    {
        $answer = json_decode($response, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($answer);
        self::assertIsBool($answer['found'] ?? null);
        self::assertIsString($answer['html'] ?? null);

        return $answer;
    }

    /**
     * @return list<string>
     */
    private function directoryQueries(): array
    {
        return array_values(array_filter(
            $this->casDb?->selects() ?? [],
            static fn(string $sql): bool => str_contains($sql, 'T_UTILISATEURS') && !str_starts_with($sql, 'DESCRIBE')
        ));
    }

    // ------------------------------------------------------------------
    // askothereditors
    // ------------------------------------------------------------------

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function malformedRouteDocIds(): iterable
    {
        yield 'negative id' => ['-1'];
        yield 'non numeric id' => ['abc'];
        yield 'array id' => [[self::DOCID]];
    }

    #[DataProvider('malformedRouteDocIds')]
    public function testAskOtherEditorsRejectsMalformedIdWithMaskedNotFound(mixed $docId): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);

        $result = $this->dispatch(
            AdministratepaperController::class,
            'askothereditors',
            $this->postRequest([
                'editor_' . self::EDITOR_UID => 'on',
                'askothereditorssubject' => 'Opinion needed',
                'askothereditorsmessage' => 'What do you think?',
            ], true, ['id' => $docId])
        );

        self::assertSame('/administratepaper/list', $result->redirectUrl());
        self::assertSame(['Le document demandé n’existe pas.'], $this->flashMessages(Ccsd_View_Helper_Message::MSG_ERROR));
        self::assertSame([[AccessLog::NOT_FOUND_MASKED, 'paper_not_in_journal', null]], $this->loggedEvents('reason', 'docid'));
        $this->assertNothingWritten();
    }

    public function testAskOtherEditorsAnswersUnknownAndOtherJournalPaperIdentically(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $this->paperRvid = null;

        $unknown = $this->dispatch(
            AdministratepaperController::class,
            'askothereditors',
            $this->postRequest([
                'editor_' . self::EDITOR_UID => 'on',
                'askothereditorssubject' => 'Opinion needed',
                'askothereditorsmessage' => 'What do you think?',
            ], true, ['id' => (string)self::DOCID])
        );
        $unknownLogs = $this->loggedEvents('reason', 'docid');
        $unknownFlash = $this->flashMessages(Ccsd_View_Helper_Message::MSG_ERROR);
        $this->clearFlashMessages();
        AccessLog::reset();

        $this->paperRvid = self::OTHER_RVID;
        $otherJournal = $this->dispatch(
            AdministratepaperController::class,
            'askothereditors',
            $this->postRequest([
                'editor_' . self::EDITOR_UID => 'on',
                'askothereditorssubject' => 'Opinion needed',
                'askothereditorsmessage' => 'What do you think?',
            ], true, ['id' => (string)self::DOCID])
        );

        self::assertSame('/administratepaper/list', $unknown->redirectUrl());
        self::assertSame($unknown->redirectUrl(), $otherJournal->redirectUrl());
        self::assertSame(['Le document demandé n’existe pas.'], $unknownFlash);
        self::assertSame($unknownFlash, $this->flashMessages(Ccsd_View_Helper_Message::MSG_ERROR));
        self::assertSame([[AccessLog::NOT_FOUND_MASKED, 'paper_not_in_journal', self::DOCID]], $unknownLogs);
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

    public function testAskOtherEditorsRefusesDeletedPaper(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $this->paperStatus = Episciences_Paper::STATUS_DELETED;

        $deleted = $this->dispatch(
            AdministratepaperController::class,
            'askothereditors',
            $this->postRequest([
                'editor_' . self::EDITOR_UID => 'on',
                'askothereditorssubject' => 'Opinion needed',
                'askothereditorsmessage' => 'What do you think?',
            ], true, ['id' => (string)self::DOCID])
        );

        self::assertSame('/administratepaper/list', $deleted->redirectUrl());
        self::assertSame([[AccessLog::HTTP_FORBIDDEN, 'deleted_or_removed', self::DOCID]], $this->loggedEvents('reason', 'docid'));
        $this->assertNothingWritten();
    }

    public function testAskOtherEditorsRefusesDeclaredConflict(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_EDITOR], self::CONFLICTED_UID);
        $this->applyJournalSettings([Episciences_Review::SETTING_SYSTEM_IS_COI_ENABLED => '1']);
        $this->withCoAuthorAndConflicts = true;

        $conflicted = $this->dispatch(
            AdministratepaperController::class,
            'askothereditors',
            $this->postRequest([
                'editor_' . self::EDITOR_UID => 'on',
                'askothereditorssubject' => 'Opinion needed',
                'askothereditorsmessage' => 'What do you think?',
            ], true, ['id' => (string)self::DOCID])
        );

        self::assertSame('/administratepaper/assigned', $conflicted->redirectUrl());
        self::assertSame([[AccessLog::HTTP_FORBIDDEN, 'conflict_of_interest', self::DOCID]], $this->loggedEvents('reason', 'docid'));
        $this->assertNothingWritten();
    }

    public function testAskOtherEditorsRejectsNonStringSubjectOrMessage(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);

        $result = $this->dispatch(
            AdministratepaperController::class,
            'askothereditors',
            $this->postRequest([
                'editor_' . self::EDITOR_UID => 'on',
                'askothereditorssubject' => ['Opinion needed'],
                'askothereditorsmessage' => 'What do you think?',
            ], true, ['id' => (string)self::DOCID])
        );

        self::assertSame('/administratepaper/view/id/' . self::DOCID, $result->redirectUrl());
        self::assertSame(['Une erreur est survenue.'], $this->flashMessages(Ccsd_View_Helper_Message::MSG_ERROR));
        self::assertSame([], $this->flashMessages('success'));
        $this->assertNothingWritten();

        $this->clearFlashMessages();
        $this->paperRvid = self::OTHER_RVID;
        $otherJournal = $this->dispatch(
            AdministratepaperController::class,
            'askothereditors',
            $this->postRequest([
                'editor_' . self::EDITOR_UID => 'on',
                'askothereditorssubject' => ['Opinion needed'],
                'askothereditorsmessage' => 'What do you think?',
            ], true, ['id' => (string)self::DOCID])
        );

        self::assertSame('/administratepaper/list', $otherJournal->redirectUrl());
        self::assertSame(['Le document demandé n’existe pas.'], $this->flashMessages(Ccsd_View_Helper_Message::MSG_ERROR));
        self::assertSame([[AccessLog::NOT_FOUND_MASKED, 'paper_not_in_journal', self::DOCID]], $this->loggedEvents('reason', 'docid'));
    }

    public function testAskOtherEditorsExcludesContributorCoAuthorAndConflictedEditorAndNotifiesEligibleEditor(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $this->applyJournalSettings([Episciences_Review::SETTING_SYSTEM_IS_COI_ENABLED => '1']);
        $this->withCoAuthorAndConflicts = true;
        $this->givenJournalEditorsFixtures();

        $result = $this->dispatch(
            AdministratepaperController::class,
            'askothereditors',
            $this->postRequest([
                'editor_' . self::AUTHOR_UID => 'on',
                'editor_' . self::CO_AUTHOR_UID => 'on',
                'editor_' . self::CONFLICTED_UID => 'on',
                'editor_' . self::EDITOR_UID => 'on',
                'askothereditorssubject' => 'Opinion needed',
                'askothereditorsmessage' => 'What do you think?',
            ], true, ['id' => (string)self::DOCID])
        );

        self::assertSame('/administratepaper/view/id/' . self::DOCID, $result->redirectUrl());
        self::assertSame(['Vos modifications ont bien été prises en compte'], $this->flashMessages('success'));
        self::assertSame(
            [
                [AccessLog::MAIL_RECIPIENTS_REFUSED, 'recipient_not_eligible', self::DOCID, self::AUTHOR_UID],
                [AccessLog::MAIL_RECIPIENTS_REFUSED, 'recipient_not_eligible', self::DOCID, self::CO_AUTHOR_UID],
                [AccessLog::MAIL_RECIPIENTS_REFUSED, 'recipient_not_eligible', self::DOCID, self::CONFLICTED_UID],
            ],
            $this->loggedEvents('reason', 'docid', 'recipient_uid')
        );

        $mails = array_values(array_filter(
            $this->db->inserts(),
            static fn(array $insert): bool => $insert['table'] === T_MAIL_LOG
        ));
        self::assertCount(1, $mails);
        self::assertStringContainsString('user' . self::EDITOR_UID . '@example.org', (string)$mails[0]['values']['TO']);
        self::assertSame('Opinion needed', $mails[0]['values']['SUBJECT']);
    }

    // ------------------------------------------------------------------
    // saverefusedmonitoring
    // ------------------------------------------------------------------

    #[DataProvider('malformedRouteDocIds')]
    public function testSaveRefusedMonitoringRejectsMalformedIdWithMaskedNotFound(mixed $docId): void
    {
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_EDITOR]);

        $request = $this->postRequest([
            'confirm_refused_monitoring' => 'Confirmer',
            'refused_monitoring_comment' => 'Out of scope',
        ], true)->setQuery(['id' => $docId]);

        $result = $this->dispatch(AdministratepaperController::class, 'saverefusedmonitoring', $request);

        self::assertSame('/administratepaper/assigned', $result->redirectUrl());
        self::assertSame(['Le document demandé n’existe pas.'], $this->flashMessages(Ccsd_View_Helper_Message::MSG_ERROR));
        self::assertSame([[AccessLog::NOT_FOUND_MASKED, 'paper_not_in_journal', null]], $this->loggedEvents('reason', 'docid'));
        $this->assertNothingWritten();
    }

    public function testSaveRefusedMonitoringAnswersUnknownAndOtherJournalPaperIdentically(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_EDITOR]);
        $this->paperRvid = null;

        $unknown = $this->dispatch(
            AdministratepaperController::class,
            'saverefusedmonitoring',
            $this->postRequest([
                'confirm_refused_monitoring' => 'Confirmer',
                'refused_monitoring_comment' => 'Out of scope',
            ], true)->setQuery(['id' => (string)self::DOCID])
        );
        $unknownLogs = $this->loggedEvents('reason', 'docid');
        $unknownFlash = $this->flashMessages(Ccsd_View_Helper_Message::MSG_ERROR);
        $this->clearFlashMessages();

        $this->paperRvid = self::OTHER_RVID;
        $otherJournal = $this->dispatch(
            AdministratepaperController::class,
            'saverefusedmonitoring',
            $this->postRequest([
                'confirm_refused_monitoring' => 'Confirmer',
                'refused_monitoring_comment' => 'Out of scope',
            ], true)->setQuery(['id' => (string)self::DOCID])
        );

        self::assertSame('/administratepaper/assigned', $unknown->redirectUrl());
        self::assertSame($unknown->redirectUrl(), $otherJournal->redirectUrl());
        self::assertSame(['Le document demandé n’existe pas.'], $unknownFlash);
        self::assertSame($unknownFlash, $this->flashMessages(Ccsd_View_Helper_Message::MSG_ERROR));
        self::assertSame([[AccessLog::NOT_FOUND_MASKED, 'paper_not_in_journal', self::DOCID]], $unknownLogs);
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

    public function testSaveRefusedMonitoringRefusesDeletedPaper(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_EDITOR], self::EDITOR_UID);
        $this->paperEditorUids = [self::EDITOR_UID];
        $this->paperStatus = Episciences_Paper::STATUS_DELETED;

        $deleted = $this->dispatch(
            AdministratepaperController::class,
            'saverefusedmonitoring',
            $this->postRequest([
                'confirm_refused_monitoring' => 'Confirmer',
                'refused_monitoring_comment' => 'Out of scope',
            ], true)->setQuery(['id' => (string)self::DOCID])
        );

        self::assertSame('/administratepaper/assigned', $deleted->redirectUrl());
        self::assertSame([[AccessLog::HTTP_FORBIDDEN, 'deleted_or_removed', self::DOCID]], $this->loggedEvents('reason', 'docid'));
        $this->assertNothingWritten();
    }

    public function testSaveRefusedMonitoringRefusesDeclaredConflict(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_EDITOR], self::CONFLICTED_UID);
        $this->paperEditorUids = [self::CONFLICTED_UID];
        $this->applyJournalSettings([Episciences_Review::SETTING_SYSTEM_IS_COI_ENABLED => '1']);
        $this->withCoAuthorAndConflicts = true;

        $conflicted = $this->dispatch(
            AdministratepaperController::class,
            'saverefusedmonitoring',
            $this->postRequest([
                'confirm_refused_monitoring' => 'Confirmer',
                'refused_monitoring_comment' => 'Out of scope',
            ], true)->setQuery(['id' => (string)self::DOCID])
        );

        self::assertSame('/administratepaper/assigned', $conflicted->redirectUrl());
        self::assertSame([[AccessLog::HTTP_FORBIDDEN, 'conflict_of_interest', self::DOCID]], $this->loggedEvents('reason', 'docid'));
        $this->assertNothingWritten();
    }

    public function testSaveRefusedMonitoringRejectsNonStringComment(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_EDITOR], self::EDITOR_UID);
        $this->paperEditorUids = [self::EDITOR_UID];

        $request = $this->postRequest([
            'confirm_refused_monitoring' => 'Confirmer',
            'refused_monitoring_comment' => ['Out of scope'],
        ], true)->setQuery(['id' => (string)self::DOCID]);

        $result = $this->dispatch(AdministratepaperController::class, 'saverefusedmonitoring', $request);

        self::assertSame('/administratepaper/assigned', $result->redirectUrl());
        self::assertSame(['Une erreur est survenue.'], $this->flashMessages(Ccsd_View_Helper_Message::MSG_ERROR));
        self::assertSame([], $this->flashMessages('success'));
        $this->assertNothingWritten();

        $this->clearFlashMessages();
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $this->paperRvid = self::OTHER_RVID;
        $otherJournal = $this->dispatch(
            AdministratepaperController::class,
            'saverefusedmonitoring',
            $this->postRequest([
                'confirm_refused_monitoring' => 'Confirmer',
                'refused_monitoring_comment' => ['Out of scope'],
            ], true)->setQuery(['id' => (string)self::DOCID])
        );

        self::assertSame('/administratepaper/list', $otherJournal->redirectUrl());
        self::assertSame(['Le document demandé n’existe pas.'], $this->flashMessages(Ccsd_View_Helper_Message::MSG_ERROR));
        self::assertSame([[AccessLog::NOT_FOUND_MASKED, 'paper_not_in_journal', self::DOCID]], $this->loggedEvents('reason', 'docid'));
    }

    public function testSaveRefusedMonitoringRecordsCommentAndUnassignsAssignedEditor(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_EDITOR], self::EDITOR_UID);
        $this->paperEditorUids = [self::EDITOR_UID];

        $request = $this->postRequest([
            'confirm_refused_monitoring' => 'Confirmer',
            'refused_monitoring_comment' => 'Out of scope',
        ], true)->setQuery(['id' => (string)self::DOCID]);

        $result = $this->dispatch(AdministratepaperController::class, 'saverefusedmonitoring', $request);

        self::assertSame('/administratepaper/assigned', $result->redirectUrl());
        self::assertSame(['Vos modifications ont bien été prises en compte'], $this->flashMessages('success'));
        self::assertSame([], $this->loggedEvents());

        $comments = array_values(array_filter(
            $this->db->inserts(),
            static fn(array $insert): bool => $insert['table'] === T_PAPER_COMMENTS
        ));
        self::assertCount(1, $comments);
        self::assertSame(Episciences_CommentsManager::TYPE_EDITOR_MONITORING_REFUSED, (int)$comments[0]['values']['TYPE']);
        self::assertSame('Out of scope', $comments[0]['values']['MESSAGE']);

        $unassignments = array_values(array_filter(
            $this->db->inserts(),
            static fn(array $insert): bool => $insert['table'] === T_ASSIGNMENTS
        ));
        self::assertCount(1, $unassignments);
        self::assertSame(Episciences_User_Assignment::STATUS_INACTIVE, $unassignments[0]['values']['STATUS']);

        $logs = array_values(array_filter(
            $this->db->inserts(),
            static fn(array $insert): bool => $insert['table'] === T_LOGS
        ));
        $actions = array_column(array_column($logs, 'values'), 'ACTION');
        self::assertContains(Episciences_Paper_Logger::CODE_EDITOR_UNASSIGNMENT, $actions);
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
        $this->db->respondTo('/stats_invitations_nbr/', [['stats_invitations_nbr' => 0]]);
        $this->db->respondTo('/stats_ratings_nbr/', [['stats_ratings_nbr' => 0]]);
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
            if (str_contains($sql, 'PAPERID IN')) {
                return [
                    ['PAPERID' => self::OWN_OTHER_PAPER_DOCID, 'DOCID' => self::OWN_OTHER_PAPER_DOCID, 'UID' => self::UID],
                    ['PAPERID' => self::OTHER_PAPER_DOCID, 'DOCID' => self::OTHER_PAPER_DOCID, 'UID' => self::AUTHOR_UID],
                ];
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
                'FLAG' => 'submitted',
                'WHEN' => '2026-01-01 00:00:00',
                'SUBMISSION_DATE' => '2026-01-01 00:00:00',
                'MODIFICATION_DATE' => '2026-01-01 00:00:00',
                'RECORD' => '<record><metadata><oai_dc:dc xmlns:oai_dc="http://www.openarchives.org/OAI/2.0/oai_dc/" xmlns:dc="http://purl.org/dc/elements/1.1/">'
                    . '<dc:title>Paper title</dc:title><dc:creator>Lovelace, Ada</dc:creator></oai_dc:dc></metadata></record>',
            ];
            $scopedRvid = preg_match('/\bRVID = (\d+)/', $sql, $matches) === 1 ? (int)$matches[1] : null;

            return $scopedRvid === null || $scopedRvid === $this->paperRvid ? [$row] : [];
        });

        $volumes = [
            self::VID => ['VID' => self::VID, 'RVID' => RVID, 'POSITION' => 1, 'titles' => '{"en":"Spring issue","fr":"Spring issue"}'],
            self::OTHER_JOURNAL_VID => ['VID' => self::OTHER_JOURNAL_VID, 'RVID' => self::OTHER_RVID, 'POSITION' => 1, 'titles' => '{"en":"Other journal issue","fr":"Other journal issue"}'],
            self::OLD_VID => ['VID' => self::OLD_VID, 'RVID' => RVID, 'POSITION' => 2, 'titles' => '{"en":"Summer issue","fr":"Summer issue"}'],
        ];
        $this->db->respondTo('/FROM `VOLUME` WHERE/', static function (string $sql) use ($volumes): array {
            if (preg_match("/\\bVID = '?(\\d+)/", $sql, $vid) !== 1 || !isset($volumes[(int)$vid[1]])) {
                return [];
            }
            $volume = $volumes[(int)$vid[1]];
            $scopedRvid = preg_match('/\bRVID = (\d+)/', $sql, $rvid) === 1 ? (int)$rvid[1] : null;

            return $scopedRvid === null || $scopedRvid === $volume['RVID'] ? [$volume] : [];
        });

        $positions = [
            self::VID => [
                ['POSITION' => 1, 'PAPERID' => self::DOCID],
                ['POSITION' => 2, 'PAPERID' => self::OWN_OTHER_PAPER_DOCID],
                ['POSITION' => 3, 'PAPERID' => self::CONFLICTED_OTHER_PAPER_DOCID],
            ],
            self::OLD_VID => [
                ['POSITION' => 1, 'PAPERID' => self::OTHER_PAPER_DOCID],
                ['POSITION' => 2, 'PAPERID' => self::UNASSIGNED_PAPER_DOCID],
            ],
        ];
        $this->db->respondTo('/FROM `VOLUME_PAPER_POSITION`/', static function (string $sql) use ($positions): array {
            return preg_match('/VID = (\d+)/', $sql, $vid) === 1 ? ($positions[(int)$vid[1]] ?? []) : [];
        });

        $this->db->respondTo('/FROM `' . preg_quote(T_PAPER_CONFLICTS, '/') . '`/', function (string $sql): array {
            if ($this->withVolumeRefresh && str_contains($sql, '`paper_id`')) {
                return [['paper_id' => self::CONFLICTED_OTHER_PAPER_DOCID]];
            }
            if ($this->withVolumeRefresh) {
                return [
                    ['cid' => 1, 'paper_id' => self::DOCID, 'by' => self::UID, 'answer' => Episciences_Paper_Conflict::AVAILABLE_ANSWER['no'], 'message' => null, 'date' => '2026-01-02 00:00:00', 'SCREEN_NAME' => 'Ada Lovelace'],
                ];
            }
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

        $this->db->respondTo('/`USER_INVITATION`/', fn(): array => $this->invitation === null ? [] : [[
            'ASSIGNMENT_ID' => 90,
            'INVITATION_ID' => 91,
            'RVID' => RVID,
            'DOCID' => self::DOCID,
            'TMP_USER' => 0,
            'UID' => $this->invitation['uid'],
            'ASSIGNMENT_STATUS' => $this->invitation['status'],
            'ASSIGNMENT_DATE' => '2026-01-02 00:00:00',
            'ASSIGNMENT_DEADLINE' => '2099-01-01 00:00:00',
            'INVITATION_AID' => 90,
            'INVITATION_STATUS' => $this->invitation['status'],
            'SENDER_UID' => self::UID,
            'INVITATION_DATE' => '2026-01-02 00:00:00',
            'EXPIRATION_DATE' => '2099-01-01 00:00:00',
        ]]);

        $this->db->respondTo("/FROM `" . preg_quote(T_ASSIGNMENTS, '/') . "` WHERE \\(ID = '?90'?\\)/", fn(): array => $this->invitation === null ? [] : [[
            'ID' => 90,
            'INVITATION_ID' => 91,
            'RVID' => RVID,
            'ITEMID' => self::DOCID,
            'ITEM' => Episciences_User_Assignment::ITEM_PAPER,
            'UID' => $this->invitation['uid'],
            'TMP_USER' => 0,
            'ROLEID' => Episciences_User_Assignment::ROLE_REVIEWER,
            'STATUS' => Episciences_User_Assignment::STATUS_PENDING,
            'WHEN' => '2026-01-02 00:00:00',
            'DEADLINE' => '2099-01-01 00:00:00',
        ]]);

        $this->db->respondTo('/FROM `' . preg_quote(T_ASSIGNMENTS, '/') . '` AS `a`/', function (string $sql): array {
            if ($this->withVolumeRefresh && str_contains($sql, 'INNER JOIN `' . T_PAPERS . '`')) {
                return array_map(
                    static fn(int $id): array => ['PAPERID' => $id, 'DOCID' => $id],
                    $this->assignedPaperIds
                );
            }
            if ($this->withVolumeAssignments && str_contains($sql, "ITEM = '" . Episciences_User_Assignment::ITEM_VOLUME . "'")) {
                $uid = null;
                if (str_contains($sql, "'" . Episciences_User_Assignment::ROLE_EDITOR . "'")) {
                    $uid = self::VOLUME_EDITOR_UID;
                } elseif (str_contains($sql, "'" . Episciences_User_Assignment::ROLE_COPY_EDITOR . "'")) {
                    $uid = self::VOLUME_COPY_EDITOR_UID;
                }
                if ($uid !== null) {
                    return [[
                        'UID' => $uid,
                        'STATUS' => Episciences_User_Assignment::STATUS_ACTIVE,
                        'WHEN' => '2026-01-01 00:00:00',
                        'LANGUEID' => 'en',
                        'SCREEN_NAME' => 'Ada Lovelace',
                    ]];
                }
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

        $this->db->respondTo('/FROM `' . preg_quote(T_ASSIGNMENTS, '/') . '`/', function (string $sql): array {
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

        $this->db->respondTo('/FROM `' . preg_quote(T_USER_ROLES, '/') . '`/', function (): array {
            if ($this->withVolumeAssignments) {
                return [
                    ['UID' => self::VOLUME_EDITOR_UID, 'RVID' => RVID, 'ROLEID' => Episciences_Acl::ROLE_EDITOR],
                    ['UID' => self::VOLUME_COPY_EDITOR_UID, 'RVID' => RVID, 'ROLEID' => Episciences_Acl::ROLE_COPY_EDITOR],
                ];
            }

            return array_map(
                static fn(int $uid): array => ['UID' => $uid, 'RVID' => RVID, 'ROLEID' => Episciences_Acl::ROLE_EDITOR],
                $this->journalEditorUids
            );
        });
    }

    private function givenJournalEditorsFixtures(): void
    {
        $this->db->respondTo('/FROM `' . preg_quote(T_USERS, '/') . '` AS `u`/', fn(): array => array_map(
            static fn(int $uid): array => ['UID' => $uid, 'SCREEN_NAME' => 'Ada Lovelace', 'LASTNAME' => 'Lovelace'],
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
            self::VOLUME_EDITOR_UID,
            self::VOLUME_COPY_EDITOR_UID,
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

        $this->directoryAccounts = $accounts;
        $casDb = new RecordingDbAdapter();
        $this->casDb = $casDb;
        $casDb->respondTo("/FROM `T_UTILISATEURS` WHERE \\(EMAIL = '([^']*)'\\)/", fn(string $sql): array => array_values(array_filter(
            $this->directoryAccounts,
            static fn(array $account): bool => str_contains($sql, "EMAIL = '" . $account['EMAIL'] . "'")
        )));
        $casDb->respondTo("/FROM `T_UTILISATEURS` WHERE \\(USERNAME = /", fn(string $sql): array => array_values(array_filter(
            $this->directoryAccounts,
            static fn(array $account): bool => str_contains($sql, "USERNAME = '" . $account['USERNAME'] . "'")
                && ($account['VALID'] === 1 || preg_match("/VALID = '?1/", $sql) !== 1)
        )));
        $casDb->respondTo("/FROM `T_UTILISATEURS` WHERE \\(LASTNAME = /", fn(string $sql): array => array_values(array_filter(
            $this->directoryAccounts,
            static fn(array $account): bool => str_contains($sql, "LASTNAME = '" . addslashes((string)$account['LASTNAME']) . "'")
        )));
        $casDb->respondTo('/FROM `T_UTILISATEURS` AS `U`/', fn(): array => array_values(array_filter(
            $this->directoryAccounts,
            static fn(array $account): bool => $account['LASTNAME'] === 'Lovelace'
        )));
        $casDb->respondTo('/^DESCRIBE `T_UTILISATEURS`/', array_map(
            static fn(string $column): array => ['Field' => $column, 'Type' => 'varchar(255)', 'Null' => 'YES', 'Key' => $column === 'UID' ? 'PRI' : '', 'Default' => null, 'Extra' => ''],
            ['UID', 'USERNAME', 'EMAIL', 'CIV', 'FIRSTNAME', 'MIDDLENAME', 'LASTNAME', 'TIME_REGISTERED', 'TIME_MODIFIED', 'VALID']
        ));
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
    private function volumeQueries(): array
    {
        return array_values(array_filter(
            $this->db->selects(),
            static fn(string $sql): bool => str_contains($sql, 'FROM `VOLUME`')
        ));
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

    private function assertRvidScopedVolumeAndAssignmentQueries(): void
    {
        foreach ($this->volumeQueries() as $sql) {
            self::assertMatchesRegularExpression('/\bRVID = ' . RVID . '\b/', $sql);
        }
        $assignmentVisibilityQueries = array_values(array_filter(
            $this->db->selects(),
            static fn(string $sql): bool => str_contains($sql, 'FROM `' . T_ASSIGNMENTS . '`')
                && str_contains($sql, 'INNER JOIN `' . T_PAPERS . '`')
        ));
        self::assertNotSame([], $assignmentVisibilityQueries);
        foreach ($assignmentVisibilityQueries as $sql) {
            self::assertMatchesRegularExpression('/\bRVID = ' . RVID . '\b/', $sql);
        }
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

    private static function layoutHelper(): Zend_Layout_Controller_Action_Helper_Layout
    {
        /** @var Zend_Layout_Controller_Action_Helper_Layout */
        return Zend_Controller_Action_HelperBroker::getStaticHelper('layout');
    }

    private static function viewRenderer(): Zend_Controller_Action_Helper_ViewRenderer
    {
        /** @var Zend_Controller_Action_Helper_ViewRenderer */
        return Zend_Controller_Action_HelperBroker::getStaticHelper('viewRenderer');
    }

    private function ensureDefaultRoutes(): void
    {
        $router = Zend_Controller_Front::getInstance()->getRouter();
        if (!$router->hasRoute('default')) {
            $router->addDefaultRoutes();
        }
    }
}
