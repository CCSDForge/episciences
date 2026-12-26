<?php

declare(strict_types=1);

namespace unit\modules\journal\controllers;

use AdministratepaperController;
use Ccsd_Db_Adapter_Cas;
use Ccsd_User_Models_UserMapper;
use Ccsd_View_Helper_Message;
use Episciences\Security\AccessLog;
use Episciences_Acl;
use Episciences_Paper;
use Episciences_Review;
use Episciences_User_AssignmentsManager;
use Episciences_Volume;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionProperty;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use unit\library\Episciences\Security\SecurityLogCaptureTrait;
use unit\modules\ControllerTestCase;
use unit\modules\support\DispatchResult;
use unit\modules\support\RecordingDbAdapter;
use Zend_Controller_Action_HelperBroker;
use Zend_Controller_Front;
use Zend_Controller_Request_HttpTestCase;
use Zend_Db_Adapter_Abstract;

require_once dirname(__DIR__, 3) . '/library/Episciences/Security/SecurityLogCaptureTrait.php';

/**
 * Reviewer invited from the paper management page (savereviewerinvitation): the invited account is neither
 * the contributor nor a co-author of the paper, nor a user who declared a conflict of interest with it when
 * the journal handles conflicts of interest; the reviewer pools come from the volume of the current journal.
 */
final class AdministratepaperReviewerInvitationEligibilityTest extends ControllerTestCase
{
    use SecurityLogCaptureTrait;

    private const int DOCID = 12;
    private const int CONTRIBUTOR_UID = 99;
    private const int REVIEWER_UID = 77;
    private const int CO_AUTHOR_UID = 14;
    private const int CONFLICTED_UID = 15;
    private const int VID = 3;
    private const string REFERER = '/administratepaper/view?id=12';
    private const int TMP_REVIEWER_ID = 501;
    private const string NOT_ELIGIBLE_MESSAGE = 'Cette personne ne peut pas être invitée à relire cet article.';

    private const string HAS_ACCOUNT_MESSAGE = 'Un compte existe déjà avec cette adresse de courriel : veuillez choisir ce compte pour inviter cette personne.';

    private ?Zend_Db_Adapter_Abstract $previousCasAdapter = null;

    /** @var array<string, mixed> */
    private array $journalSettings = [];

    /** A temporary account has already been invited as a reviewer by the journal */
    private bool $tmpReviewerOfTheJournal = false;

    private ?int $invitedUid = null;

    /** The accounts found by their address are activated (VALID = 1) */
    private bool $accountsActivated = true;

    /** @var array<string, mixed> settings of the volume of the current journal */
    private array $volumeSettings = [];

    #[\Override]
    public static function setUpBeforeClass(): void
    {
        self::loadController('journal', 'AdministratepaperController');
    }

    #[\Override]
    protected function setUp(): void
    {
        Episciences_User_AssignmentsManager::setCachePool(new ArrayAdapter(0, false));
        Zend_Controller_Action_HelperBroker::getStaticHelper('viewRenderer')->view?->clearVars();
        $router = Zend_Controller_Front::getInstance()->getRouter();
        if (!$router->hasRoute('default')) {
            $router->addDefaultRoutes();
        }
        self::takeFlashMessages('success');
        self::takeFlashMessages(Ccsd_View_Helper_Message::MSG_ERROR);

        $this->db->respondTo('/FROM `REVIEW_SETTING` WHERE \\(RVID = ' . RVID . '\\)/', function (): array {
            $settings = array_merge(['invitation_deadline' => '1 month'], $this->journalSettings);

            return array_map(
                static fn(string $setting, mixed $value): array => ['RVID' => RVID, 'SETTING' => $setting, 'VALUE' => $value],
                array_keys($settings),
                array_values($settings)
            );
        });
        $this->givenJournal();
        $this->db->respondTo('/FROM `PAPERS`/', [[
            'DOCID' => self::DOCID,
            'PAPERID' => self::DOCID,
            'RVID' => RVID,
            'VID' => self::VID,
            'SID' => 0,
            'UID' => self::CONTRIBUTOR_UID,
            'STATUS' => Episciences_Paper::STATUS_BEING_REVIEWED,
            'VERSION' => 1,
            'IDENTIFIER' => '1234',
            'REPOID' => 1,
            'FLAG' => 'submitted',
            'WHEN' => '2026-01-01 00:00:00',
            'SUBMISSION_DATE' => '2026-01-01 00:00:00',
            'MODIFICATION_DATE' => '2026-01-01 00:00:00',
            'RECORD' => '<record><metadata><oai_dc:dc xmlns:oai_dc="http://www.openarchives.org/OAI/2.0/oai_dc/" xmlns:dc="http://purl.org/dc/elements/1.1/">'
                . '<dc:title>Paper title</dc:title></oai_dc:dc></metadata></record>',
        ]]);
        // Only the volume VID of the current journal is found
        $this->db->respondTo('/FROM `' . preg_quote(T_VOLUME_SETTINGS, '/') . '`/', fn(): array => array_map(
            static fn(string $setting, mixed $value): array => ['SETTING' => $setting, 'VALUE' => $value],
            array_keys($this->volumeSettings),
            array_values($this->volumeSettings)
        ));
        $this->db->respondTo('/FROM `' . preg_quote(T_VOLUMES, '/') . '` WHERE/', static fn(string $sql): array => preg_match("/\\bVID = '?" . self::VID . "\\b/", $sql) === 1
            && preg_match("/\\bRVID = '?" . RVID . "\\b/", $sql) === 1
            ? [['VID' => self::VID, 'RVID' => RVID, 'POSITION' => 1, 'BIB_REFERENCE' => null]]
            : []);
        // The reviewer with an account already invited to review the paper
        $this->db->respondTo('/FROM `' . preg_quote(T_ASSIGNMENTS, '/') . '` AS `a`.*LAST_ID/s', fn(): array => $this->invitedUid === null ? [] : [[
            'UID' => $this->invitedUid, 'STATUS' => 'pending', 'WHEN' => '2026-01-01 00:00:00', 'LANGUEID' => 'en', 'SCREEN_NAME' => 'Ada Lovelace',
        ]]);
        // The co-author of the paper
        $this->db->respondTo('/FROM `' . preg_quote(T_ASSIGNMENTS, '/') . '`.*TMP_USER = 1/s', fn(): array => $this->tmpReviewerOfTheJournal ? [['UID' => self::TMP_REVIEWER_ID]] : []);
        $this->db->respondTo('/FROM `' . preg_quote(T_ASSIGNMENTS, '/') . '`/', static fn(string $sql): array => str_contains($sql, "ROLEID = '" . Episciences_Acl::ROLE_CO_AUTHOR . "'")
            ? [[
                'ID' => 40, 'RVID' => RVID, 'ITEM' => 'paper', 'ITEMID' => self::DOCID, 'UID' => self::CO_AUTHOR_UID, 'TMP_USER' => 0,
                'ROLEID' => Episciences_Acl::ROLE_CO_AUTHOR, 'STATUS' => 'active', 'WHEN' => '2026-01-01 00:00:00',
            ]]
            : []);
        // Answers to the conflict of interest question: the logged user has none, one user declared one
        $this->db->respondTo('/FROM `' . preg_quote(T_PAPER_CONFLICTS, '/') . '`/', static fn(string $sql): array => str_contains($sql, 'SELECT DISTINCT')
            ? [['by' => self::CONFLICTED_UID]]
            : [['cid' => 1, 'paper_id' => self::DOCID, 'by' => self::UID, 'answer' => 'no', 'message' => null, 'date' => '2026-01-02 00:00:00', 'SCREEN_NAME' => 'Ada Lovelace']]);

        // Accounts are only found in the account cache, never in a real CAS database
        $casDb = new RecordingDbAdapter();
        $casDb->respondTo('/^DESCRIBE `T_UTILISATEURS`/', array_map(
            static fn(string $column): array => ['Field' => $column, 'Type' => 'varchar(255)', 'Null' => 'YES', 'Key' => $column === 'UID' ? 'PRI' : '', 'Default' => null, 'Extra' => ''],
            ['UID', 'USERNAME', 'EMAIL', 'CIV', 'FIRSTNAME', 'MIDDLENAME', 'LASTNAME', 'TIME_REGISTERED', 'TIME_MODIFIED', 'VALID']
        ));
        // Search by address: user<uid>@example.org, whatever the case as in the database
        $casDb->respondTo('/EMAIL = /', fn(string $sql): array => preg_match("/EMAIL = 'user(\\d+)@example\.org'/i", $sql, $match) === 1
            && ($this->accountsActivated || preg_match('/VALID = \'?1/', $sql) !== 1)
            ? [['UID' => (int)$match[1], 'USERNAME' => 'user' . $match[1], 'EMAIL' => 'user' . $match[1] . '@example.org', 'CIV' => '', 'FIRSTNAME' => 'Ada', 'LASTNAME' => 'Lovelace']]
            : []);
        $property = new ReflectionProperty(Ccsd_Db_Adapter_Cas::class, 'cas_adapter');
        $previous = $property->getValue();
        $this->previousCasAdapter = $previous instanceof Zend_Db_Adapter_Abstract ? $previous : null;
        $property->setValue(null, $casDb);
        $accounts = [];
        foreach ([self::CONTRIBUTOR_UID, self::REVIEWER_UID, self::CO_AUTHOR_UID, self::CONFLICTED_UID] as $uid) {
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

        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $this->captureSecurityLog();
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->releaseSecurityLog();
        Episciences_User_AssignmentsManager::setCachePool(new ArrayAdapter(0, false));
        self::accountCache([]);
        (new ReflectionProperty(Ccsd_Db_Adapter_Cas::class, 'cas_adapter'))->setValue(null, $this->previousCasAdapter);
        self::takeFlashMessages('success');
        self::takeFlashMessages(Ccsd_View_Helper_Message::MSG_ERROR);
    }

    /**
     * @param array<int, array<string, mixed>> $accounts accounts of the CAS database, by UID
     */
    private static function accountCache(array $accounts): void
    {
        (new ReflectionProperty(Ccsd_User_Models_UserMapper::class, '_cache'))->setValue(null, $accounts);
    }

    /**
     * @return list<string> messages of the namespace, which is emptied
     */
    private static function takeFlashMessages(string $namespace): array
    {
        $flash = Zend_Controller_Action_HelperBroker::getStaticHelper('FlashMessenger');
        $messages = $flash->setNamespace($namespace)->getCurrentMessages();
        $flash->clearCurrentMessages();

        return array_values($messages);
    }

    /**
     * @param array<string, mixed> $reviewer
     */
    private static function reviewerField(array $reviewer): string
    {
        return json_encode($reviewer, JSON_THROW_ON_ERROR);
    }

    /**
     * @param array<string, mixed> $fields posted fields replacing the default ones
     * @param array<string, mixed> $params query parameters of the form action (docid, vid, special_issue)
     */
    private function invitationRequest(bool $xhr, array $fields = [], array $params = []): Zend_Controller_Request_HttpTestCase
    {
        $post = array_merge([
            'csrf_token' => $this->requestToken(),
            'referer' => self::REFERER,
            'reviewer' => self::reviewerField(['id' => self::REVIEWER_UID, 'invitation_type' => 1, 'email' => 'user77@example.org', 'full_name' => 'Ada Lovelace', 'locale' => 'en']),
            'deadline' => '2026-03-01',
            'subject' => 'Invitation',
            'body' => 'Would you review this paper?',
        ], $fields);
        // A field set to null is not posted
        $post = array_filter($post, static fn(mixed $value): bool => $value !== null);
        $params = array_merge(['docid' => (string)self::DOCID], $params);

        return $xhr ? $this->xhrPostRequest($post, false, $params) : $this->postRequest($post, false, $params);
    }

    private function invite(Zend_Controller_Request_HttpTestCase $request): DispatchResult
    {
        return $this->dispatch(AdministratepaperController::class, 'savereviewerinvitation', $request);
    }

    private function inviteReviewer(int $uid, bool $xhr = true): DispatchResult
    {
        return $this->invite($this->invitationRequest($xhr, [
            'reviewer' => self::reviewerField(['id' => $uid, 'invitation_type' => 1, 'email' => 'user' . $uid . '@example.org', 'full_name' => 'Ada Lovelace', 'locale' => 'en']),
        ]));
    }

    /**
     * Reviewer pools the invited reviewer was added to: 0 for the journal pool, a volume id otherwise
     *
     * @return list<int>
     */
    private function poolVolumes(): array
    {
        $vids = [];
        foreach ($this->db->queries() as $query) {
            if (str_contains($query['sql'], 'INTO ' . T_REVIEWER_POOL)) {
                $vids[] = (int)$query['bind'][1];
            }
        }

        return $vids;
    }

    /**
     * @return list<int> users given a reviewer assignment
     */
    private function assignedReviewers(): array
    {
        $uids = [];
        foreach ($this->db->inserts() as $insert) {
            if ($insert['table'] === T_ASSIGNMENTS) {
                $uids[] = (int)$insert['values']['UID'];
            }
        }

        return $uids;
    }

    private function assertNothingWritten(): void
    {
        self::assertSame([], $this->db->inserts());
        self::assertSame([], $this->db->updates());
        self::assertSame([], $this->db->deletes());
        self::assertSame([], $this->poolVolumes());
    }

    private function assertAnsweredWith(DispatchResult $result, int $status): void
    {
        self::assertSame($status, $result->statusCode());
        self::assertSame('', $result->body());
        self::assertNull($result->redirectUrl());
        self::assertSame([], self::takeFlashMessages(Ccsd_View_Helper_Message::MSG_ERROR));
        $this->assertNothingWritten();
    }

    // ------------------------------------------------------------------
    // Invitations sent
    // ------------------------------------------------------------------

    public function testReviewerWithAnAccountIsInvitedAndJoinsTheJournalAndVolumePools(): void
    {
        $result = $this->invite($this->invitationRequest(false, [], ['vid' => (string)self::VID]));

        self::assertSame(self::REFERER, $result->redirectUrl());
        self::assertSame(['Votre invitation a bien été envoyée.'], self::takeFlashMessages('success'));
        self::assertSame([self::REVIEWER_UID], $this->assignedReviewers());
        self::assertSame([0, self::VID], $this->poolVolumes());
        self::assertSame([], $this->loggedEvents());
    }

    public function testNewReviewerWithoutAccountIsInvitedByMail(): void
    {
        $result = $this->invite($this->invitationRequest(false, [
            'reviewer' => self::reviewerField(['id' => 0, 'invitation_type' => 3, 'email' => 'new@example.org', 'full_name' => 'Ada Lovelace', 'firstname' => 'Ada', 'lastname' => 'Lovelace', 'locale' => 'en']),
        ]));

        self::assertSame(self::REFERER, $result->redirectUrl());
        self::assertSame(['Votre invitation a bien été envoyée.'], self::takeFlashMessages('success'));
        self::assertContains('USER_TMP', array_column($this->db->inserts(), 'table'));
        self::assertSame([], $this->loggedEvents());
    }

    public function testReviewerWithoutTieToThePaperIsInvitedWhenAnotherUserDeclaredAConflict(): void
    {
        $this->journalSettings = [Episciences_Review::SETTING_SYSTEM_IS_COI_ENABLED => '1'];

        $this->inviteReviewer(self::REVIEWER_UID);

        self::assertSame(['Votre invitation a bien été envoyée.'], self::takeFlashMessages('success'));
        self::assertSame([self::REVIEWER_UID], $this->assignedReviewers());
    }

    public function testDeclaredConflictOnlyCountsWhenTheJournalHandlesConflicts(): void
    {
        $this->inviteReviewer(self::CONFLICTED_UID);

        self::assertSame(['Votre invitation a bien été envoyée.'], self::takeFlashMessages('success'));
        self::assertSame([self::CONFLICTED_UID], $this->assignedReviewers());
    }

    public function testSpecialIssueOfAJournalWithEncapsulatedReviewersKeepsTheReviewerInTheVolumePool(): void
    {
        $this->journalSettings = [Episciences_Review::SETTING_ENCAPSULATE_REVIEWERS => '1'];
        $this->volumeSettings = [Episciences_Volume::SETTING_SPECIAL_ISSUE => '1'];

        $this->invite($this->invitationRequest(true, [], ['vid' => (string)self::VID]));

        self::assertSame([self::VID], $this->poolVolumes());
    }

    public function testSpecialIssueComesFromTheVolumeNotFromTheRequest(): void
    {
        $this->journalSettings = [Episciences_Review::SETTING_ENCAPSULATE_REVIEWERS => '1'];

        $this->invite($this->invitationRequest(true, [], ['vid' => (string)self::VID, 'special_issue' => 'true']));

        self::assertSame([0, self::VID], $this->poolVolumes());
    }

    public function testInvitationWithCopiesIsSent(): void
    {
        $result = $this->invite($this->invitationRequest(false, ['cc' => 'copy@example.org', 'bcc' => 'hidden@example.org;other@example.org']));

        self::assertSame(self::REFERER, $result->redirectUrl());
        self::assertSame(['Votre invitation a bien été envoyée.'], self::takeFlashMessages('success'));
        self::assertSame([self::REVIEWER_UID], $this->assignedReviewers());
    }

    public function testExistingTemporaryAccountIsInvitedWhateverTheUserIdsOfThePaper(): void
    {
        // Temporary accounts have their own ids: this one has the id of the contributor's account
        $this->tmpReviewerOfTheJournal = true;
        $this->db->respondTo('/FROM `USER_TMP`/', [['ID' => self::CONTRIBUTOR_UID, 'EMAIL' => 'tmp-account@example.org', 'FIRSTNAME' => 'Ada', 'LASTNAME' => 'Lovelace', 'LANG' => 'en']]);

        $result = $this->invite($this->invitationRequest(false, [
            'reviewer' => self::reviewerField(['id' => self::CONTRIBUTOR_UID, 'invitation_type' => 3, 'email' => 'tmp-account@example.org', 'full_name' => 'Ada Lovelace', 'locale' => 'en']),
        ]));

        self::assertSame(self::REFERER, $result->redirectUrl());
        self::assertSame([], self::takeFlashMessages(Ccsd_View_Helper_Message::MSG_ERROR));
        self::assertSame(['Votre invitation a bien été envoyée.'], self::takeFlashMessages('success'));
        self::assertSame([self::CONTRIBUTOR_UID], $this->assignedReviewers());
        self::assertSame([], $this->loggedEvents());
    }

    // ------------------------------------------------------------------
    // Reviewers who may not be invited
    // ------------------------------------------------------------------

    public function testInvitationPageOffersTheReviewersWithoutTieToThePaperOnly(): void
    {
        self::givenPageAssets();
        $this->journalSettings = ['rating_deadline' => '2 month'];
        $reviewers = [self::REVIEWER_UID, self::CO_AUTHOR_UID, self::CONTRIBUTOR_UID];
        // Reviewers of the journal
        $this->db->respondTo('/FROM `' . preg_quote(T_USERS, '/') . '` AS `u`/', array_map(
            static fn(int $uid): array => ['UID' => $uid, 'SCREEN_NAME' => 'Ada Lovelace', 'LASTNAME' => 'Lovelace'],
            $reviewers
        ));
        $this->db->respondTo('/FROM `' . preg_quote(T_USERS, '/') . '`/', array_map(
            static fn(int $uid): array => [
                'UID' => $uid, 'uuid' => '00000000-0000-4000-8000-0000000000' . $uid, 'LANGUEID' => 'en', 'SCREEN_NAME' => 'Ada Lovelace',
                'USERNAME' => 'user' . $uid, 'EMAIL' => 'user' . $uid . '@example.org', 'CIV' => '', 'LASTNAME' => 'Lovelace',
                'FIRSTNAME' => 'Ada', 'MIDDLENAME' => '', 'REGISTRATION_DATE' => '2026-01-01 00:00:00',
                'MODIFICATION_DATE' => '2026-01-01 00:00:00', 'IS_VALID' => 1,
            ],
            $reviewers
        ));
        $this->db->respondTo('/FROM `' . preg_quote(T_USER_ROLES, '/') . '`/', array_map(
            static fn(int $uid): array => ['UID' => $uid, 'RVID' => RVID, 'ROLEID' => Episciences_Acl::ROLE_REVIEWER],
            $reviewers
        ));

        $result = $this->dispatch(AdministratepaperController::class, 'invitereviewer', $this->xhrPostRequest(['docid' => (string)self::DOCID]));

        self::assertSame(200, $result->statusCode());
        self::assertSame([self::REVIEWER_UID], array_map('intval', array_keys((array)$result->view?->reviewers)));
    }

    public function testInvitationWithoutReviewerIsRejected(): void
    {
        $request = $this->invitationRequest(true, ['reviewer' => null]);
        $deprecations = [];
        set_error_handler(static function (int $level, string $message) use (&$deprecations): bool {
            $deprecations[] = $message;
            return true;
        }, E_DEPRECATED);
        try {
            $result = $this->invite($request);
        } finally {
            restore_error_handler();
        }

        self::assertSame([], $deprecations, 'the missing reviewer is not decoded');
        $this->assertAnsweredWith($result, 400);
    }


    /**
     * @return iterable<string, array{int, array<string, string>}>
     */
    public static function reviewersTiedToThePaper(): iterable
    {
        yield 'contributor' => [self::CONTRIBUTOR_UID, []];
        yield 'co-author' => [self::CO_AUTHOR_UID, []];
        yield 'declared conflict of interest' => [self::CONFLICTED_UID, [Episciences_Review::SETTING_SYSTEM_IS_COI_ENABLED => '1']];
    }

    /**
     * @param array<string, string> $journalSettings
     */
    #[DataProvider('reviewersTiedToThePaper')]
    public function testReviewerTiedToThePaperIsNotInvited(int $uid, array $journalSettings): void
    {
        $this->journalSettings = $journalSettings;

        $result = $this->inviteReviewer($uid);

        $this->assertAnsweredWith($result, 403);
        self::assertSame([[AccessLog::HTTP_FORBIDDEN, 'reviewer_not_eligible']], $this->loggedEvents());
    }

    public function testFormInvitingAReviewerTiedToThePaperGoesBackWithAMessage(): void
    {
        $result = $this->inviteReviewer(self::CO_AUTHOR_UID, false);

        self::assertSame(self::REFERER, $result->redirectUrl());
        self::assertSame([self::NOT_ELIGIBLE_MESSAGE], self::takeFlashMessages(Ccsd_View_Helper_Message::MSG_ERROR));
        $this->assertNothingWritten();
        self::assertSame([[AccessLog::ACCESS_REDIRECTED, 'reviewer_not_eligible']], $this->loggedEvents());
    }

    private function inviteNewReviewer(string $email, bool $xhr): DispatchResult
    {
        return $this->invite($this->invitationRequest($xhr, [
            'reviewer' => self::reviewerField(['id' => null, 'invitation_type' => 3, 'email' => $email, 'full_name' => 'Ada Lovelace', 'firstname' => 'Ada', 'lastname' => 'Lovelace', 'locale' => 'en']),
        ]));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function addressesOfAnAccount(): iterable
    {
        yield 'same address' => ['user77@example.org'];
        yield 'other case' => ['User77@Example.org'];
        yield 'spaces around' => [' user77@example.org '];
    }

    #[DataProvider('addressesOfAnAccount')]
    public function testNoTemporaryAccountIsCreatedForTheAddressOfAnAccount(string $email): void
    {
        $result = $this->inviteNewReviewer($email, true);

        $this->assertAnsweredWith($result, 403);
        self::assertSame([[AccessLog::HTTP_FORBIDDEN, 'reviewer_has_account']], $this->loggedEvents());
    }

    public function testAddressOfAnAccountNotActivatedYetIsInvitedWithATemporaryAccount(): void
    {
        $this->accountsActivated = false;

        $this->inviteNewReviewer('user77@example.org', false);

        self::assertSame(['Votre invitation a bien été envoyée.'], self::takeFlashMessages('success'));
        self::assertContains('USER_TMP', array_column($this->db->inserts(), 'table'));
        self::assertSame([], $this->loggedEvents());
    }

    /**
     * @param array<string, string> $journalSettings
     */
    #[DataProvider('reviewersTiedToThePaper')]
    public function testAddressOfAReviewerTiedToThePaperIsNotInvitedEvenWhenTheAccountIsNotActivated(int $uid, array $journalSettings): void
    {
        $this->journalSettings = $journalSettings;

        foreach ([true, false] as $activated) {
            $this->accountsActivated = $activated;

            $this->assertAnsweredWith($this->inviteNewReviewer('user' . $uid . '@example.org', true), 403);
        }
        self::assertSame(array_fill(0, 2, [AccessLog::HTTP_FORBIDDEN, 'reviewer_not_eligible']), $this->loggedEvents());
    }

    /**
     * @param array<string, string> $journalSettings
     */
    #[DataProvider('reviewersTiedToThePaper')]
    public function testExistingTemporaryAccountWithTheAddressOfAReviewerTiedToThePaperIsNotInvited(int $uid, array $journalSettings): void
    {
        $this->journalSettings = $journalSettings;
        $this->tmpReviewerOfTheJournal = true;
        $this->db->respondTo('/FROM `USER_TMP`/', [['ID' => 501, 'EMAIL' => 'user' . $uid . '@example.org', 'FIRSTNAME' => 'Ada', 'LASTNAME' => 'Lovelace', 'LANG' => 'en']]);

        // The posted address is not trusted: the one of the temporary account counts
        $result = $this->invite($this->invitationRequest(true, [
            'reviewer' => self::reviewerField(['id' => 501, 'invitation_type' => 3, 'email' => 'other@example.org', 'full_name' => 'Ada Lovelace', 'locale' => 'en']),
        ]));

        $this->assertAnsweredWith($result, 403);
        self::assertSame([[AccessLog::HTTP_FORBIDDEN, 'reviewer_not_eligible']], $this->loggedEvents());
    }

    private function openInvitationOfTheReviewer(int $uid): DispatchResult
    {
        self::givenPageAssets();
        $this->journalSettings += ['rating_deadline' => '2 month'];
        $this->invitedUid = $uid;

        return $this->dispatch(AdministratepaperController::class, 'invitereviewer', $this->xhrPostRequest([
            'docid' => (string)self::DOCID, 'reinvite_uid' => (string)$uid,
        ]));
    }

    /**
     * @param array<string, string> $journalSettings
     */
    #[DataProvider('reviewersTiedToThePaper')]
    public function testReviewerWithAnAccountTiedToThePaperIsRefusedBeforeTheMailIsWritten(int $uid, array $journalSettings): void
    {
        $this->journalSettings = $journalSettings;

        $result = $this->openInvitationOfTheReviewer($uid);

        self::assertSame(200, $result->statusCode());
        self::assertNull($result->view?->js_uid, 'the page opens on the choice of a reviewer');
        self::assertSame(self::NOT_ELIGIBLE_MESSAGE, $result->view?->reinvitationRefusal);
    }

    public function testReviewerWithAnAccountWithoutTieToThePaperIsInvitedAgain(): void
    {
        $result = $this->openInvitationOfTheReviewer(self::REVIEWER_UID);

        self::assertSame(self::REVIEWER_UID, $result->view?->js_uid);
        $reviewers = json_decode((string)$result->view->allJsReviewers, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($reviewers);
        self::assertSame([self::REVIEWER_UID], array_keys($reviewers));
        self::assertNull($result->view->reinvitationRefusal);
    }

    private static function givenPageAssets(): void
    {
        foreach (['VENDOR_JQUERY_UI_THEME_CSS', 'VENDOR_TINYMCE_JQUERY', 'VENDOR_TINYMCE', 'TINYMCE_DIR'] as $constant) {
            if (!defined($constant)) {
                define($constant, '');
            }
        }
    }

    private function openInvitationOfTheTemporaryReviewer(string $email): DispatchResult
    {
        self::givenPageAssets();
        $this->journalSettings += ['rating_deadline' => '2 month'];
        $this->tmpReviewerOfTheJournal = true;
        $this->db->respondTo('/FROM `USER_TMP`/', [['ID' => self::TMP_REVIEWER_ID, 'EMAIL' => $email, 'FIRSTNAME' => 'Ada', 'LASTNAME' => 'Lovelace', 'LANG' => 'en']]);

        return $this->dispatch(AdministratepaperController::class, 'invitereviewer', $this->xhrPostRequest([
            'docid' => (string)self::DOCID, 'reinvite_uid' => (string)self::TMP_REVIEWER_ID,
        ]));
    }

    /**
     * @param array<string, string> $journalSettings
     */
    #[DataProvider('reviewersTiedToThePaper')]
    public function testTemporaryReviewerWithTheAddressOfAReviewerTiedToThePaperIsRefusedBeforeTheMailIsWritten(int $uid, array $journalSettings): void
    {
        $this->journalSettings = $journalSettings;
        $this->accountsActivated = false;

        $result = $this->openInvitationOfTheTemporaryReviewer('user' . $uid . '@example.org');

        self::assertSame(200, $result->statusCode());
        self::assertNull($result->view?->js_uid, 'the page opens on the choice of a reviewer');
        self::assertSame(self::NOT_ELIGIBLE_MESSAGE, $result->view?->reinvitationRefusal);
    }

    public function testTemporaryReviewerWithoutTieToThePaperIsInvitedAgain(): void
    {
        $result = $this->openInvitationOfTheTemporaryReviewer('tmp-account@example.org');

        self::assertSame(self::TMP_REVIEWER_ID, $result->view?->js_uid);
        self::assertStringContainsString('tmp-account@example.org', (string)$result->view->allJsReviewers);
        self::assertNull($result->view->reinvitationRefusal);
    }

    public function testFormInvitingTheAddressOfAnAccountGoesBackWithAMessage(): void
    {
        $result = $this->inviteNewReviewer('user77@example.org', false);

        self::assertSame(self::REFERER, $result->redirectUrl());
        self::assertSame([self::HAS_ACCOUNT_MESSAGE], self::takeFlashMessages(Ccsd_View_Helper_Message::MSG_ERROR));
        $this->assertNothingWritten();
        self::assertSame([[AccessLog::ACCESS_REDIRECTED, 'reviewer_has_account']], $this->loggedEvents());
    }

    // ------------------------------------------------------------------
    // Requests
    // ------------------------------------------------------------------

    public function testInvitationIsSentByPostOnly(): void
    {
        $result = $this->invite($this->getRequest(['docid' => (string)self::DOCID]));

        self::assertSame(405, $result->statusCode());
        self::assertNull($result->redirectUrl());
        $this->assertNothingWritten();
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function textFields(): iterable
    {
        foreach (['reviewer', 'subject', 'body', 'cc', 'bcc', 'deadline', 'referer'] as $field) {
            yield $field => [$field];
        }
    }

    #[DataProvider('textFields')]
    public function testTextFieldPostedAsAListIsRejected(string $field): void
    {
        $result = $this->invite($this->invitationRequest(true, [$field => ['a', 'b']]));

        $this->assertAnsweredWith($result, 400);
    }

    public function testExpiredFormIsAnsweredWithItsStatusToAnAjaxRequest(): void
    {
        $result = $this->invite($this->invitationRequest(true, ['csrf_token' => 'expired-token']));

        $this->assertAnsweredWith($result, 403);
    }

    public function testReviewerThatIsNotAnAccountIsAnsweredWithItsStatusToAnAjaxRequest(): void
    {
        $result = $this->invite($this->invitationRequest(true, ['reviewer' => self::reviewerField(['id' => 'abc', 'invitation_type' => 1])]));

        $this->assertAnsweredWith($result, 400);
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function volumesOutsideTheJournal(): iterable
    {
        yield 'unknown volume' => ['8'];
        yield 'negative id' => ['-3'];
        yield 'text' => ['abc'];
        yield 'list' => [[(string)self::VID]];
    }

    #[DataProvider('volumesOutsideTheJournal')]
    public function testVolumeOutsideTheJournalIsAnsweredAsUnknown(mixed $vid): void
    {
        $result = $this->invite($this->invitationRequest(true, [], ['vid' => $vid]));

        $this->assertAnsweredWith($result, 404);
        self::assertSame([[AccessLog::NOT_FOUND_MASKED, 'volume_not_in_journal']], $this->loggedEvents());
    }

    public function testInvitationWithoutVolumeJoinsTheJournalPoolOnly(): void
    {
        $this->invite($this->invitationRequest(true, [], ['vid' => '']));

        self::assertSame([0], $this->poolVolumes());
    }
}
