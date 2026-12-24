<?php

declare(strict_types=1);

namespace unit\modules\journal\controllers;

use AdministratepaperController;
use Ccsd_Db_Adapter_Cas;
use Ccsd_User_Models_UserMapper;
use Episciences_Acl;
use Episciences_CommentsManager;
use Episciences_Paper_Logger;
use Episciences_Review;
use Episciences_User;
use Episciences_User_Assignment;
use Episciences_User_AssignmentsManager;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionProperty;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use unit\library\Episciences\Security\SecurityLogCaptureTrait;
use unit\modules\ControllerTestCase;
use unit\modules\support\DispatchResult;
use unit\modules\support\RecordingDbAdapter;
use Zend_Controller_Action_HelperBroker;
use Zend_Controller_Front;
use Zend_Db_Adapter_Abstract;
use Zend_Locale;
use Zend_Registry;

require_once dirname(__DIR__, 3) . '/library/Episciences/Security/SecurityLogCaptureTrait.php';

/**
 * Editors and copy editors assigned to a paper (saveeditors, savecopyeditors): each new assignee holds
 * a role offered for the assignment, and is neither the contributor nor a co-author of the paper,
 * nor a user who declared a conflict of interest with it or declined to handle it.
 */
final class AdministratepaperAssignmentTargetsTest extends ControllerTestCase
{
    use SecurityLogCaptureTrait;

    private const int DOCID = 64;
    private const int CONTRIBUTOR_UID = 999;
    private const int EDITOR_UID = 12;
    private const int OUTSIDER_UID = 13;
    private const int CO_AUTHOR_UID = 14;
    private const int CONFLICTED_UID = 15;
    private const int DECLINING_UID = 16;
    private const int VOLUME_EDITOR_UID = 17;
    private const int CURRENT_ASSIGNEE_UID = 20;
    private const int VID = 3;

    private const string NOT_ELIGIBLE_MESSAGE = 'Cette personne ne peut pas être assignée à cet article.';

    private mixed $previousLocale = null;

    private ?Zend_Db_Adapter_Abstract $previousCasAdapter = null;

    /** @var array<string, string> */
    private array $journalSettings = [];

    private int $paperVid = 0;

    /** @var list<int> users holding, in the journal, a role offered for the assignment */
    private array $roleHolders = [
        self::EDITOR_UID, self::CONTRIBUTOR_UID, self::CO_AUTHOR_UID, self::CONFLICTED_UID, self::DECLINING_UID,
    ];

    /** @var list<int> */
    private array $currentAssignees = [];

    /** @var list<int> editors of the volume of the paper */
    private array $volumeUsers = [self::VOLUME_EDITOR_UID];
    /** @var list<int> copy editors of the volume of the paper */
    private array $volumeCopyEditors = [];
    /** @var list<int> users whose account is not valid */
    private array $invalidAccounts = [];

    #[\Override]
    public static function setUpBeforeClass(): void
    {
        self::loadController('journal', 'AdministratepaperController');
    }

    #[\Override]
    protected function setUp(): void
    {
        // The accounts read by a test are kept in memory
        Episciences_User::clearStaticCache();
        $registry = Zend_Registry::getInstance();
        $this->previousLocale = $registry->isRegistered('Zend_Locale') ? $registry->get('Zend_Locale') : null;
        $registry->set('Zend_Locale', new Zend_Locale('en_US'));
        Episciences_User_AssignmentsManager::setCachePool(new ArrayAdapter(0, false));
        Zend_Controller_Action_HelperBroker::getStaticHelper('viewRenderer')->view?->clearVars();
        $router = Zend_Controller_Front::getInstance()->getRouter();
        if (!$router->hasRoute('default')) {
            $router->addDefaultRoutes();
        }

        $this->db->respondTo('/FROM `REVIEW_SETTING` WHERE \\(RVID = ' . RVID . '\\)/', fn(): array => array_map(
            static fn(string $setting, string $value): array => ['RVID' => RVID, 'SETTING' => $setting, 'VALUE' => $value],
            array_keys($this->journalSettings),
            array_values($this->journalSettings)
        ));
        $this->givenJournal();
        $this->db->respondTo('/FROM `REVIEW` WHERE \(CODE = /', [['RVID' => RVID, 'CODE' => 'unittests', 'NAME' => 'Unit tests', 'STATUS' => 1]]);
        $this->db->respondTo('/FROM `PAPERS`/', fn(): array => [[
            'DOCID' => self::DOCID,
            'PAPERID' => self::DOCID,
            'RVID' => RVID,
            'VID' => $this->paperVid,
            'SID' => 0,
            'UID' => self::CONTRIBUTOR_UID,
            'STATUS' => 0,
            'VERSION' => 1,
            'IDENTIFIER' => '1234',
            'REPOID' => 1,
            'FLAG' => 'submitted',
            'WHEN' => '2026-01-01 00:00:00',
            'SUBMISSION_DATE' => '2026-01-01 00:00:00',
            'MODIFICATION_DATE' => '2026-01-01 00:00:00',
            'PUBLICATION_DATE' => null,
            'RECORD' => '<record><metadata><oai_dc:dc xmlns:oai_dc="http://www.openarchives.org/OAI/2.0/oai_dc/" xmlns:dc="http://purl.org/dc/elements/1.1/">'
                . '<dc:title>Paper title</dc:title><dc:creator>Lovelace, Ada</dc:creator></oai_dc:dc></metadata></record>',
        ]]);
        $this->db->respondTo('/FROM `VOLUME` WHERE/', fn(string $sql): array => preg_match("/\\bVID = '?" . self::VID . "\\b/", $sql) === 1
            ? [['VID' => self::VID, 'RVID' => RVID, 'POSITION' => 1, 'BIB_REFERENCE' => null]]
            : []);
        $this->db->respondTo('/FROM `USER` AS `u`/', fn(): array => array_map(
            static fn(int $uid): array => ['UID' => $uid, 'SCREEN_NAME' => 'Ada Lovelace', 'LASTNAME' => 'Lovelace'],
            $this->roleHolders
        ));
        $this->db->respondTo('/FROM `' . preg_quote(T_ASSIGNMENTS, '/') . '` AS `a`/', fn(string $sql): array => $this->latestAssignmentRows($sql));
        $this->db->respondTo('/FROM `' . preg_quote(T_ASSIGNMENTS, '/') . '`/', fn(string $sql): array => $this->assignmentRows($sql));
        // Answers to the conflict of interest question: the logged user has none, one user declared one
        $this->db->respondTo('/FROM `' . preg_quote(T_PAPER_CONFLICTS, '/') . '`/', static fn(string $sql): array => str_contains($sql, 'SELECT DISTINCT')
            ? [['by' => self::CONFLICTED_UID]]
            : [
                ['cid' => 1, 'paper_id' => self::DOCID, 'by' => self::UID, 'answer' => 'no', 'message' => null, 'date' => '2026-01-02 00:00:00', 'SCREEN_NAME' => 'Ada Lovelace'],
                ['cid' => 2, 'paper_id' => self::DOCID, 'by' => self::CONFLICTED_UID, 'answer' => 'yes', 'message' => null, 'date' => '2026-01-02 00:00:00', 'SCREEN_NAME' => 'Ada Lovelace'],
            ]);
        $this->db->respondTo('/FROM `' . preg_quote(T_PAPER_COMMENTS, '/') . '`/', fn(string $sql): array => str_contains($sql, (string)Episciences_CommentsManager::TYPE_EDITOR_MONITORING_REFUSED)
            ? [['PCID' => 1, 'DOCID' => self::DOCID, 'UID' => self::DECLINING_UID, 'TYPE' => Episciences_CommentsManager::TYPE_EDITOR_MONITORING_REFUSED, 'MESSAGE' => 'No', 'WHEN' => '2026-01-02 00:00:00', 'PARENTID' => null, 'FILE' => null, 'OPTIONS' => null, 'DEADLINE' => null]]
            : []);
        $this->db->respondTo('/FROM `' . preg_quote(T_USERS, '/') . '`/', fn(string $sql): array => $this->userRows($sql));
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);

        // Accounts are only found in the account cache, never in a real CAS database
        $casDb = new RecordingDbAdapter();
        $casDb->respondTo('/^DESCRIBE `T_UTILISATEURS`/', array_map(
            static fn(string $column): array => ['Field' => $column, 'Type' => 'varchar(255)', 'Null' => 'YES', 'Key' => $column === 'UID' ? 'PRI' : '', 'Default' => null, 'Extra' => ''],
            ['UID', 'USERNAME', 'EMAIL', 'CIV', 'FIRSTNAME', 'MIDDLENAME', 'LASTNAME', 'TIME_REGISTERED', 'TIME_MODIFIED', 'VALID']
        ));
        $property = new ReflectionProperty(Ccsd_Db_Adapter_Cas::class, 'cas_adapter');
        $previous = $property->getValue();
        $this->previousCasAdapter = $previous instanceof Zend_Db_Adapter_Abstract ? $previous : null;
        $property->setValue(null, $casDb);
        $accounts = [];
        foreach ([self::CONTRIBUTOR_UID, self::EDITOR_UID, self::CONFLICTED_UID, self::DECLINING_UID, self::VOLUME_EDITOR_UID, self::CURRENT_ASSIGNEE_UID, self::UID] as $uid) {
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
        self::accountCache($accounts);
    }

    #[\Override]
    protected function tearDown(): void
    {
        // The accounts read by a test are kept in memory
        Episciences_User::clearStaticCache();
        Episciences_User_AssignmentsManager::setCachePool(new ArrayAdapter(0, false));
        self::accountCache([]);
        (new ReflectionProperty(Ccsd_Db_Adapter_Cas::class, 'cas_adapter'))->setValue(null, $this->previousCasAdapter);
        if ($this->previousLocale !== null) {
            Zend_Registry::set('Zend_Locale', $this->previousLocale);
        } else {
            Zend_Registry::getInstance()->offsetUnset('Zend_Locale');
        }
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function assignmentSaves(): iterable
    {
        yield 'editors' => ['saveeditors', 'editors', Episciences_User_Assignment::ROLE_EDITOR];
        yield 'copy editors' => ['savecopyeditors', 'copyeditors', Episciences_User_Assignment::ROLE_COPY_EDITOR];
    }

    // ------------------------------------------------------------------
    // Assignments written
    // ------------------------------------------------------------------

    #[DataProvider('assignmentSaves')]
    public function testRoleHolderWithoutTieToThePaperIsAssigned(string $action, string $field, string $role): void
    {
        $result = $this->save($action, $field, [(string)self::EDITOR_UID]);

        $this->assertAssigned($result, $role, [self::EDITOR_UID]);
    }

    public function testEditorOfThePaperVolumeIsAssigned(): void
    {
        $this->paperVid = self::VID;

        $result = $this->save('saveeditors', 'editors', [(string)self::VOLUME_EDITOR_UID]);

        $this->assertAssigned($result, Episciences_User_Assignment::ROLE_EDITOR, [self::VOLUME_EDITOR_UID]);
    }

    #[DataProvider('assignmentSaves')]
    public function testDeclaredConflictDoesNotPreventTheAssignmentWhenTheJournalDoesNotHandleConflicts(string $action, string $field, string $role): void
    {
        $result = $this->save($action, $field, [(string)self::CONFLICTED_UID]);

        $this->assertAssigned($result, $role, [self::CONFLICTED_UID]);
    }

    public function testCopyEditorWhoDeclinedToEditThePaperIsAssigned(): void
    {
        $result = $this->save('savecopyeditors', 'copyeditors', [(string)self::DECLINING_UID]);

        $this->assertAssigned($result, Episciences_User_Assignment::ROLE_COPY_EDITOR, [self::DECLINING_UID]);
    }

    #[DataProvider('assignmentSaves')]
    public function testCurrentAssigneeIsKeptAndCanBeRemoved(string $action, string $field, string $role): void
    {
        // The current assignee no longer holds an offered role: keeping or removing them stays possible
        $this->currentAssignees = [self::CURRENT_ASSIGNEE_UID];

        $kept = $this->save($action, $field, [(string)self::CURRENT_ASSIGNEE_UID]);

        self::assertSame(['result' => true], $kept->json());
        self::assertSame([], $this->db->inserts());
        self::assertSame([], $this->db->updates());

        $removed = $this->save($action, $field, []);

        self::assertSame(['result' => true], $removed->json());
        self::assertSame([], $this->loggedEvents());
        $removal = $this->writesOf(T_ASSIGNMENTS);
        self::assertCount(1, $removal, 'the removal is saved');
        self::assertSame(self::CURRENT_ASSIGNEE_UID, (int)$removal[0]['UID']);
        self::assertSame($role, $removal[0]['ROLEID']);
        self::assertSame(Episciences_User_Assignment::STATUS_INACTIVE, $removal[0]['STATUS']);
    }

    // ------------------------------------------------------------------
    // Assignments refused
    // ------------------------------------------------------------------

    /**
     * @return iterable<string, array{string, string, int}>
     */
    public static function ineligibleAssignees(): iterable
    {
        foreach (self::assignmentSaves() as $label => [$action, $field]) {
            yield "$label: no offered role" => [$action, $field, self::OUTSIDER_UID];
            yield "$label: contributor" => [$action, $field, self::CONTRIBUTOR_UID];
            yield "$label: co-author" => [$action, $field, self::CO_AUTHOR_UID];
            yield "$label: declared conflict" => [$action, $field, self::CONFLICTED_UID];
        }
        yield 'editors: declined to handle the paper' => ['saveeditors', 'editors', self::DECLINING_UID];
    }

    #[DataProvider('ineligibleAssignees')]
    public function testOnlyEligibleUsersAreAssigned(string $action, string $field, int $uid): void
    {
        $this->journalSettings[Episciences_Review::SETTING_SYSTEM_IS_COI_ENABLED] = '1';

        // The eligible editor is not assigned either: the whole form is refused
        $result = $this->save($action, $field, [(string)self::EDITOR_UID, (string)$uid]);

        self::assertSame(403, $result->statusCode());
        self::assertSame(['result' => false, 'message' => self::NOT_ELIGIBLE_MESSAGE], $result->json());
        self::assertSame(
            [['http_forbidden', 'assignment_target_not_eligible', self::DOCID, $uid]],
            $this->loggedEvents('reason', 'docid', 'target_uid')
        );
        $this->assertNothingWritten();
    }

    public function testVolumeEditorWhoseAccountIsNotValidIsNotAssigned(): void
    {
        $this->paperVid = self::VID;
        $this->invalidAccounts = [self::VOLUME_EDITOR_UID];

        $result = $this->save('saveeditors', 'editors', [(string)self::VOLUME_EDITOR_UID]);

        self::assertSame(403, $result->statusCode());
        $this->assertNothingWritten();
    }

    #[DataProvider('assignmentSaves')]
    public function testRemovalIsNotSavedWithARefusedAssignment(string $action, string $field): void
    {
        $this->currentAssignees = [self::CURRENT_ASSIGNEE_UID];

        $result = $this->save($action, $field, [(string)self::OUTSIDER_UID]);

        self::assertSame(403, $result->statusCode());
        $this->assertNothingWritten();
    }

    /**
     * @return iterable<string, array{string, string, mixed}>
     */
    public static function malformedAssignees(): iterable
    {
        foreach (self::assignmentSaves() as $label => [$action, $field]) {
            yield "$label: nested list" => [$action, $field, [[(string)self::EDITOR_UID]]];
            yield "$label: text" => [$action, $field, ['twelve']];
            yield "$label: zero" => [$action, $field, ['0']];
            yield "$label: negative" => [$action, $field, ['-12']];
            yield "$label: single value" => [$action, $field, (string)self::EDITOR_UID];
        }
    }

    #[DataProvider('malformedAssignees')]
    public function testAssigneesAreAListOfUserIds(string $action, string $field, mixed $assignees): void
    {
        $result = $this->dispatch(AdministratepaperController::class, $action, $this->postRequest([
            'docid' => (string)self::DOCID,
            'type' => $field,
            $field => $assignees,
        ], true));

        self::assertSame(400, $result->statusCode());
        self::assertSame(['result' => false, 'message' => 'Invalid request'], $result->json());
        $this->assertNothingWritten();
    }

    // ------------------------------------------------------------------
    // Assignment forms
    // ------------------------------------------------------------------

    /**
     * @return iterable<string, array{string, string, list<int>}>
     */
    public static function assignmentForms(): iterable
    {
        // Offered: the role holders of the journal and the users of the volume, without the contributor,
        // the co-author, the users who declared a conflict and the editor who declined the paper
        yield 'editors' => ['editorsform', 'editors', [self::EDITOR_UID, self::VOLUME_EDITOR_UID]];
        yield 'copy editors' => ['copyeditorsform', 'copyEditors', [self::EDITOR_UID, self::DECLINING_UID]];
    }

    /**
     * @param list<int> $expected
     */
    #[DataProvider('assignmentForms')]
    public function testFormsOfferOnlyEligibleUsers(string $action, string $viewVariable, array $expected): void
    {
        $this->journalSettings[Episciences_Review::SETTING_SYSTEM_IS_COI_ENABLED] = '1';
        Zend_Registry::set('reviewSettings', $this->journalSettings);
        // A user of the volume who declared a conflict of interest
        $this->volumeUsers = [self::VOLUME_EDITOR_UID, self::CONFLICTED_UID];

        self::assertSame($expected, $this->offeredUsers($action, $viewVariable));
    }

    /**
     * The copy editors of a volume hold the role in the journal: they only differ from the copy editors of the
     * journal once assigned to the paper, when they declared a conflict of interest
     */
    public function testCopyEditorsFormKeepsTheAssignedCopyEditorOfTheVolumeWhoDeclaredAConflict(): void
    {
        $this->journalSettings[Episciences_Review::SETTING_SYSTEM_IS_COI_ENABLED] = '1';
        Zend_Registry::set('reviewSettings', $this->journalSettings);
        $this->currentAssignees = [self::CONFLICTED_UID];
        $this->volumeCopyEditors = [self::CONFLICTED_UID];

        self::assertSame(
            [self::EDITOR_UID, self::CONFLICTED_UID, self::DECLINING_UID],
            $this->offeredUsers('copyeditorsform', 'copyEditors')
        );
    }

    public function testEditorsFormOffersUsersWhoDeclaredAConflictWhenTheJournalDoesNotHandleConflicts(): void
    {
        Zend_Registry::set('reviewSettings', []);
        $this->volumeUsers = [self::VOLUME_EDITOR_UID, self::CONFLICTED_UID];

        self::assertSame([self::EDITOR_UID, self::CONFLICTED_UID, self::VOLUME_EDITOR_UID], $this->offeredUsers('editorsform', 'editors'));
    }

    public function testEditorsFormDoesNotOfferTheVolumeEditorWhoseAccountIsNotValid(): void
    {
        Zend_Registry::set('reviewSettings', []);
        $this->invalidAccounts = [self::VOLUME_EDITOR_UID];

        self::assertSame([self::EDITOR_UID, self::CONFLICTED_UID], $this->offeredUsers('editorsform', 'editors'));
    }

    public function testEditorsFormKeepsTheAssignedVolumeEditorWhoseAccountIsNotValid(): void
    {
        Zend_Registry::set('reviewSettings', []);
        $this->invalidAccounts = [self::VOLUME_EDITOR_UID];
        $this->currentAssignees = [self::VOLUME_EDITOR_UID];

        self::assertContains(self::VOLUME_EDITOR_UID, $this->offeredUsers('editorsform', 'editors'));
    }

    public function testEditorsFormKeepsTheCurrentEditors(): void
    {
        Zend_Registry::set('reviewSettings', []);
        $this->currentAssignees = [self::CO_AUTHOR_UID];

        self::assertSame([self::EDITOR_UID, self::CO_AUTHOR_UID, self::CONFLICTED_UID, self::VOLUME_EDITOR_UID], $this->offeredUsers('editorsform', 'editors'));
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    /**
     * Uids offered by an assignment form of the paper, in ascending order
     *
     * @return list<int>
     */
    private function offeredUsers(string $action, string $viewVariable): array
    {
        $this->paperVid = self::VID;
        $result = $this->dispatch(AdministratepaperController::class, $action, $this->postRequest([
            'docid' => (string)self::DOCID,
            'vid' => (string)self::VID,
        ]));

        $offered = $result->view?->{$viewVariable};
        self::assertIsArray($offered);
        $uids = array_map('intval', array_keys($offered));
        sort($uids);

        return $uids;
    }

    /**
     * @param list<string> $assignees
     */
    private function save(string $action, string $field, array $assignees): DispatchResult
    {
        Episciences_User_AssignmentsManager::setCachePool(new ArrayAdapter(0, false));

        return $this->dispatch(AdministratepaperController::class, $action, $this->postRequest([
            'docid' => (string)self::DOCID,
            'type' => $field,
            $field => $assignees,
        ], true));
    }

    /**
     * @param list<int> $uids
     */
    private function assertAssigned(DispatchResult $result, string $role, array $uids): void
    {
        self::assertSame(200, $result->statusCode());
        self::assertSame(['result' => true], $result->json());
        self::assertSame([], $this->loggedEvents());

        $assigned = [];
        foreach ($this->writesOf(T_ASSIGNMENTS) as $values) {
            self::assertSame($role, $values['ROLEID'] ?? null);
            self::assertSame(self::DOCID, (int)($values['ITEMID'] ?? 0));
            $assigned[] = (int)($values['UID'] ?? 0);
        }
        self::assertSame($uids, $assigned);

        $logged = array_map(static fn(array $values): mixed => $values['ACTION'] ?? null, $this->writesOf(T_LOGS));
        $expectedLog = $role === Episciences_User_Assignment::ROLE_EDITOR
            ? Episciences_Paper_Logger::CODE_EDITOR_ASSIGNMENT
            : Episciences_Paper_Logger::CODE_COPY_EDITOR_ASSIGNMENT;
        self::assertContains($expectedLog, $logged);
    }

    /**
     * Values inserted into $table
     *
     * @return list<array<string, mixed>>
     */
    private function writesOf(string $table): array
    {
        $writes = [];
        foreach ($this->db->inserts() as $insert) {
            if ($insert['table'] === $table) {
                $writes[] = $insert['values'];
            }
        }

        return $writes;
    }

    private function assertNothingWritten(): void
    {
        self::assertSame([], $this->db->inserts());
        self::assertSame([], $this->db->updates());
        self::assertSame([], $this->db->deletes());
    }

    /**
     * Other assignments of the paper: its co-author
     *
     * @return list<array<string, mixed>>
     */
    private function assignmentRows(string $sql): array
    {
        if (str_contains($sql, "'" . Episciences_Acl::ROLE_CO_AUTHOR . "'")) {
            return [$this->assignmentRow(self::CO_AUTHOR_UID, Episciences_Acl::ROLE_CO_AUTHOR)];
        }

        return [];
    }

    /**
     * Latest assignments of each user: the editors or copy editors of the volume of the paper, the current
     * editors or copy editors of the paper
     *
     * @return list<array<string, mixed>>
     */
    private function latestAssignmentRows(string $sql): array
    {
        $isVolume = str_contains($sql, "'" . Episciences_User_Assignment::ITEM_VOLUME . "'");
        $isCopyEditorRole = str_contains($sql, "ROLEID = '" . Episciences_User_Assignment::ROLE_COPY_EDITOR . "'");
        $uids = match (true) {
            $isVolume && $isCopyEditorRole => $this->volumeCopyEditors,
            $isVolume => $this->volumeUsers,
            default => $this->currentAssignees,
        };

        return array_map(static fn(int $uid): array => [
            'UID' => $uid,
            'STATUS' => Episciences_User_Assignment::STATUS_ACTIVE,
            'WHEN' => '2026-01-01 00:00:00',
            'LANGUEID' => 'en',
            'SCREEN_NAME' => 'Ada Lovelace',
        ], $uids);
    }

    /**
     * @return array<string, mixed>
     */
    private function assignmentRow(int $uid, string $role): array
    {
        // UID first: some assignments are read by fetchAssoc(), keyed by the first column
        return [
            'UID' => $uid,
            'ID' => 100 + $uid,
            'RVID' => RVID,
            'ITEMID' => self::DOCID,
            'ITEM' => Episciences_User_Assignment::ITEM_PAPER,
            'TMP_USER' => 0,
            'ROLEID' => $role,
            'STATUS' => Episciences_User_Assignment::STATUS_ACTIVE,
            'WHEN' => '2026-01-01 00:00:00',
            'DEADLINE' => null,
        ];
    }

    /**
     * Local accounts of the users looked up, by one UID or by a list of UIDs
     *
     * @return list<array<string, mixed>>
     */
    private function userRows(string $sql): array
    {
        if (preg_match("/UID (?:= (\\d+)|IN \\(([\\d, ']+)\\))/", $sql, $matches) !== 1) {
            return [];
        }
        $uids = preg_split('/\\D+/', ($matches[2] ?? '') !== '' ? $matches[2] : $matches[1], -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_map(fn(string $uid): array => [
            'UID' => (int)$uid,
            'uuid' => sprintf('00000000-0000-4000-8000-%012d', (int)$uid),
            'LANGUEID' => 'en',
            'SCREEN_NAME' => 'Ada Lovelace',
            'IS_VALID' => in_array((int)$uid, $this->invalidAccounts, true) ? 0 : 1,
        ], $uids);
    }

    /**
     * @param array<int, array<string, mixed>> $accounts accounts of the CAS database, by UID
     */
    private static function accountCache(array $accounts): void
    {
        (new ReflectionProperty(Ccsd_User_Models_UserMapper::class, '_cache'))->setValue(null, $accounts);
    }
}
