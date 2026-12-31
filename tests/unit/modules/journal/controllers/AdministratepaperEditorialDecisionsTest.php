<?php

declare(strict_types=1);

namespace unit\modules\journal\controllers;

use AdministratepaperController;
use Ccsd_Db_Adapter_Cas;
use Ccsd_View_Helper_Message;
use Episciences\Security\AccessLog;
use Episciences_Acl;
use Episciences_CommentsManager;
use Episciences_Mail_Template;
use Episciences_Mail_TemplatesManager;
use Episciences_Paper;
use Episciences_Paper_Logger;
use Episciences_PapersManager;
use Episciences_Review;
use Episciences_User;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionProperty;
use unit\library\Episciences\Security\SecurityLogCaptureTrait;
use unit\modules\ControllerTestCase;
use unit\modules\support\DispatchResult;
use unit\modules\support\PendingReviewerInvitationTrait;
use unit\modules\support\RecordingDbAdapter;
use Zend_Controller_Action_HelperBroker;
use Zend_Controller_Front;
use Zend_Controller_Request_HttpTestCase;
use Zend_Db_Adapter_Abstract;
use Zend_Locale;
use Zend_Registry;
use Zend_Session_Namespace;

require_once dirname(__DIR__, 3) . '/library/Episciences/Security/SecurityLogCaptureTrait.php';

/**
 * Editorial decisions on a paper (accept, refuse, publish, revision request): each one is the answer to the form
 * displayed on the paper management page, recognised by its form token.
 */
final class AdministratepaperEditorialDecisionsTest extends ControllerTestCase
{
    use PendingReviewerInvitationTrait;
    use SecurityLogCaptureTrait;

    private const int DOCID = 12;
    private const string VIEW_URL = '/administratepaper/view?id=12';
    private const string LIST_URL = '/administratepaper/list';
    private const int AUTHOR_UID = 99;
    private const int EDITOR_UID = 55;

    /** @var array<string, string> journal settings */
    private array $settings = [];

    /** @var array<string, mixed> row of the paper */
    private array $paperRow = [];

    /** @var list<int> copy editors assigned to the paper */
    private array $copyEditorUids = [];

    /** @var list<int> editors assigned to the paper */
    private array $editorUids = [];

    private ?Zend_Db_Adapter_Abstract $previousCasAdapter = null;

    private ?RecordingDbAdapter $casDb = null;

    #[\Override]
    public static function setUpBeforeClass(): void
    {
        self::loadController('journal', 'AdministratepaperController');
    }

    #[\Override]
    protected function setUp(): void
    {
        // Accounts are never read from a real CAS database
        $this->casDb = $casDb = new RecordingDbAdapter();
        $casDb->respondTo('/^DESCRIBE `T_UTILISATEURS`/', array_map(
            static fn(string $column): array => ['Field' => $column, 'Type' => 'varchar(255)', 'Null' => 'YES', 'Key' => $column === 'UID' ? 'PRI' : '', 'Default' => null, 'Extra' => ''],
            ['UID', 'USERNAME', 'EMAIL', 'CIV', 'FIRSTNAME', 'MIDDLENAME', 'LASTNAME', 'TIME_REGISTERED', 'TIME_MODIFIED', 'VALID']
        ));
        $this->previousCasAdapter = self::casAdapter($casDb);
        $router = Zend_Controller_Front::getInstance()->getRouter();
        if (!$router->hasRoute('default')) {
            $router->addDefaultRoutes();
        }
        self::takeFlashMessages(Ccsd_View_Helper_Message::MSG_ERROR);

        $this->settings = [];
        $this->copyEditorUids = [];
        $this->editorUids = [];
        $this->paperRow = [
            'DOCID' => self::DOCID,
            'PAPERID' => self::DOCID,
            'RVID' => RVID,
            'VID' => 0,
            'SID' => 0,
            'UID' => self::AUTHOR_UID,
            'STATUS' => Episciences_Paper::STATUS_BEING_REVIEWED,
            'VERSION' => 1,
            'IDENTIFIER' => '0123.45678',
            'REPOID' => 2,
            'FLAG' => 'submitted',
            'WHEN' => '2026-01-01 00:00:00',
            'SUBMISSION_DATE' => '2026-01-01 00:00:00',
            'MODIFICATION_DATE' => '2026-01-01 00:00:00',
        ];
        // Settings, paper and copy editors are read when the query is run: each test sets them first
        $this->db->respondTo('/FROM `REVIEW_SETTING` WHERE/', fn(): array => array_map(
            static fn(string $setting, string $value): array => ['RVID' => RVID, 'SETTING' => $setting, 'VALUE' => $value],
            array_keys($this->settings),
            array_values($this->settings)
        ));
        $this->givenJournal();
        $this->db->respondTo('/FROM `PAPERS`/', fn(): array => [$this->paperRow]);
        $this->db->respondTo("/ROLEID = 'copyeditor'/", fn(): array => self::assignmentRows($this->copyEditorUids));
        $this->db->respondTo("/ROLEID = 'editor'/", fn(): array => self::assignmentRows($this->editorUids));
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
    }

    /**
     * @param list<int> $uids
     * @return list<array<string, mixed>>
     */
    private static function assignmentRows(array $uids): array
    {
        return array_map(
            static fn(int $uid): array => ['UID' => $uid, 'STATUS' => 'active', 'WHEN' => '2026-01-01 00:00:00', 'LANGUEID' => 'en', 'SCREEN_NAME' => 'Ada Lovelace'],
            $uids
        );
    }

    #[\Override]
    protected function tearDown(): void
    {
        self::casAdapter($this->previousCasAdapter);
        self::takeFlashMessages(Ccsd_View_Helper_Message::MSG_ERROR);
    }

    /**
     * Replaces the adapter of the CAS database, returns the previous one
     */
    private static function casAdapter(?Zend_Db_Adapter_Abstract $adapter): ?Zend_Db_Adapter_Abstract
    {
        $property = new ReflectionProperty(Ccsd_Db_Adapter_Cas::class, 'cas_adapter');
        $previous = $property->getValue();
        $property->setValue(null, $adapter);

        return $previous instanceof Zend_Db_Adapter_Abstract ? $previous : null;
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
     * Runs the request with the user warnings raised by the token check silenced
     */
    private function send(string $action, Zend_Controller_Request_HttpTestCase $request): DispatchResult
    {
        set_error_handler(static fn(): bool => true, E_USER_WARNING);
        try {
            return $this->dispatch(AdministratepaperController::class, $action, $request);
        } finally {
            restore_error_handler();
        }
    }

    private function assertNothingWritten(): void
    {
        self::assertSame([], $this->casDb?->selects(), 'the author of the paper is not read');
        self::assertSame([], $this->db->inserts());
        self::assertSame([], $this->db->updates());
        self::assertSame([], $this->db->deletes());
    }

    /**
     * Decision, its route parameters, its form token and the fields of its form
     *
     * @return iterable<string, array{string, array<string, string>, string, array<string, string>}>
     */
    public static function decisions(): iterable
    {
        yield 'acceptance' => ['accept', [], 'csrf_accept_12', ['acceptancesubject' => 'Accepted', 'acceptancemessage' => 'Congratulations']];
        yield 'refusal' => ['refuse', [], 'csrf_refuse_12', ['refusalsubject' => 'Refused', 'refusalmessage' => 'Sorry']];
        yield 'publication' => ['publish', [], 'csrf_publish_12', ['publicationsubject' => 'Published', 'publicationmessage' => 'Online']];
        yield 'minor revision request' => [
            'revision',
            ['type' => 'minor'],
            'csrf_revision_minor_12',
            ['minorrevisionsubject' => 'Revision', 'minorrevisionmessage' => 'Please revise', 'minorrevisiondeadline' => ''],
        ];
    }

    /**
     * @param array<string, string> $params
     * @param array<string, string> $fields
     */
    #[DataProvider('decisions')]
    public function testDecisionWithoutItsFormTokenChangesNothing(string $action, array $params, string $tokenName, array $fields): void
    {
        $request = $this->postRequest($fields, false, ['id' => (string)self::DOCID] + $params);

        $result = $this->send($action, $request);

        self::assertSame(self::VIEW_URL, $result->redirectUrl());
        $this->assertNothingWritten();
    }

    /**
     * @param array<string, string> $params
     * @param array<string, string> $fields
     */
    #[DataProvider('decisions')]
    public function testDecisionWithAnotherFormTokenChangesNothing(string $action, array $params, string $tokenName, array $fields): void
    {
        // The form was displayed: its token is in the session
        $session = new Zend_Session_Namespace('Zend_Form_Element_Hash_unique_' . $tokenName);
        $session->hash = 'token-of-the-displayed-form';
        $request = $this->postRequest([$tokenName => 'token-of-another-form'] + $fields, false, ['id' => (string)self::DOCID] + $params);

        $result = $this->send($action, $request);

        self::assertSame(self::VIEW_URL, $result->redirectUrl());
        $this->assertNothingWritten();
        unset($session->hash);
    }

    public function testRevisionRequestOfAnUnknownTypeIsRefusedBeforeReadingThePaper(): void
    {
        $request = $this->getRequest([], ['id' => (string)self::DOCID, 'type' => 'other']);

        $result = $this->send('revision', $request);

        self::assertSame(self::VIEW_URL, $result->redirectUrl());
        self::assertSame(["Les modifications n'ont pas abouti : type incorrect !"], self::takeFlashMessages(Ccsd_View_Helper_Message::MSG_ERROR));
        foreach ($this->db->selects() as $sql) {
            self::assertStringNotContainsString('`PAPERS`', $sql);
        }
        $this->assertNothingWritten();
    }

    /**
     * Field of the form token of a displayed form (stored in the session as the form display stores it)
     *
     * @return array<string, string>
     */
    private static function displayedFormToken(string $tokenName): array
    {
        $session = new Zend_Session_Namespace('Zend_Form_Element_Hash_unique_' . $tokenName);
        $session->hash = 'token-of-the-displayed-form';

        return [$tokenName => 'token-of-the-displayed-form'];
    }

    /**
     * @param array<string, string> $params
     * @param array<string, string> $fields
     */
    private function sendDisplayedForm(string $action, array $params, string $tokenName, array $fields, mixed $docId = self::DOCID): DispatchResult
    {
        $request = $this->postRequest(self::displayedFormToken($tokenName) + $fields, false, ['id' => $docId] + $params);

        return $this->send($action, $request);
    }

    private const string FINAL_VERSION = Episciences_PapersManager::ACCEPTED_ASK_AUTHORS_FINAL_VERSION_ACTION_TYPE;

    /**
     * Every decision form, the final version request included
     *
     * @return iterable<string, array{string, array<string, string>, string, array<string, string>}>
     */
    public static function decisionForms(): iterable
    {
        yield from self::decisions();
        yield 'final version request' => [
            'acceptedaskauhorfinalversion',
            ['type' => self::FINAL_VERSION],
            'csrf_' . self::FINAL_VERSION . '_12',
            [
                self::FINAL_VERSION . 'revisionsubject' => 'Final version',
                self::FINAL_VERSION . 'revisionmessage' => 'Please send it',
                self::FINAL_VERSION . 'revisiondeadline' => '',
            ],
        ];
    }

    /**
     * Paper, user and journal of each refused decision, with the logged reason
     *
     * @return iterable<string, array{array<string, mixed>, list<string>, int, array<string, string>, mixed, array{string, string}}>
     */
    private static function refusedPapers(): iterable
    {
        $secretary = [Episciences_Acl::ROLE_SECRETARY];
        yield 'paper of another journal' => [['RVID' => RVID + 1], $secretary, self::UID, [], self::DOCID, [AccessLog::NOT_FOUND_MASKED, 'other_journal']];
        yield 'deleted paper' => [['STATUS' => Episciences_Paper::STATUS_DELETED], $secretary, self::UID, [], self::DOCID, [AccessLog::HTTP_FORBIDDEN, 'deleted_or_removed']];
        yield 'own submission' => [[], [Episciences_Acl::ROLE_SECRETARY, Episciences_Acl::ROLE_AUTHOR], self::AUTHOR_UID, [], self::DOCID, [AccessLog::HTTP_FORBIDDEN, 'own_submission']];
        yield 'conflict of interest' => [[], $secretary, self::UID, [Episciences_Review::SETTING_SYSTEM_IS_COI_ENABLED => '1'], self::DOCID, [AccessLog::HTTP_FORBIDDEN, 'conflict_of_interest']];
        yield 'identifier that is not a number' => [[], $secretary, self::UID, [], 'abc', [AccessLog::NOT_FOUND_MASKED, 'paper_not_in_journal']];
        yield 'identifier zero' => [[], $secretary, self::UID, [], '0', [AccessLog::NOT_FOUND_MASKED, 'paper_not_in_journal']];
        yield 'list of identifiers' => [[], $secretary, self::UID, [], [(string)self::DOCID], [AccessLog::NOT_FOUND_MASKED, 'paper_not_in_journal']];
    }

    /**
     * @return iterable<string, array{string, array<string, string>, string, array<string, string>, array<string, mixed>, list<string>, int, array<string, string>, mixed, array{string, string}}>
     */
    public static function refusedDecisions(): iterable
    {
        foreach (self::decisionForms() as $decision => $form) {
            foreach (self::refusedPapers() as $case => $paper) {
                yield "$decision, $case" => [...$form, ...$paper];
            }
        }
    }

    /**
     * @param array<string, string> $params
     * @param array<string, string> $fields
     * @param array<string, mixed> $paperChanges
     * @param list<string> $roles
     * @param array<string, string> $settings
     * @param array{string, string} $loggedEvent
     */
    #[DataProvider('refusedDecisions')]
    public function testDecisionIsTakenOnAPaperTheUserManages(
        string $action,
        array $params,
        string $tokenName,
        array $fields,
        array $paperChanges,
        array $roles,
        int $uid,
        array $settings,
        mixed $docId,
        array $loggedEvent
    ): void {
        $this->settings = $settings + [Episciences_Review::SETTING_SYSTEM_PAPER_FINAL_DECISION_ALLOW_REVISION => '1'];
        $this->paperRow = $paperChanges + $this->paperRow;
        $this->logInAs($roles, $uid);

        $result = $this->sendDisplayedForm($action, $params, $tokenName, $fields, $docId);

        self::assertSame(self::LIST_URL, $result->redirectUrl());
        $this->assertNothingWritten();
        self::assertContains($loggedEvent, $this->loggedEvents());
    }

    /**
     * @param array<string, string> $params
     * @param array<string, string> $fields
     */
    #[DataProvider('decisionForms')]
    public function testXhrDecisionOnAnUnknownPaperIsAnsweredNotFound(string $action, array $params, string $tokenName, array $fields): void
    {
        $this->settings = [Episciences_Review::SETTING_SYSTEM_PAPER_FINAL_DECISION_ALLOW_REVISION => '1'];
        $this->paperRow['RVID'] = RVID + 1;
        $request = $this->xhrPostRequest(self::displayedFormToken($tokenName) + $fields, false, ['id' => (string)self::DOCID] + $params);

        $result = $this->send($action, $request);

        self::assertSame(404, $result->statusCode());
        self::assertNull($result->redirectUrl());
        $this->assertNothingWritten();
    }

    public function testAcceptanceCancelsThePendingReviewerInvitations(): void
    {
        $this->paperRow['RECORD'] = self::RECORD_WITH_AUTHOR;
        $this->givenPendingReviewerInvitation(self::DOCID);

        $this->sendDisplayedForm('accept', [], 'csrf_accept_12', ['acceptancesubject' => 'Accepted', 'acceptancemessage' => 'Congratulations']);

        $this->assertPendingReviewerInvitationCancelled(self::DOCID);
    }

    public function testMailToAPendingReviewerOfAnAcceptedPaperGivesItsNumberAndLink(): void
    {
        $this->paperRow['RECORD'] = self::RECORD_WITH_AUTHOR;
        $this->givenPendingReviewerInvitation(self::DOCID);
        $key = Episciences_Mail_TemplatesManager::TYPE_REVIEWER_PAPER_ACCEPTED_STOP_PENDING_REVIEWING;
        // The default template of the application, in English
        Zend_Registry::set('languages', ['en']);
        $this->db->respondTo("/FROM `MAIL_TEMPLATE` WHERE \\(`KEY` = '" . $key . "'/", [
            ['ID' => 1, 'PARENTID' => null, 'RVID' => null, 'RVCODE' => null, 'KEY' => $key, 'TYPE' => 'paper_reviewer'],
        ]);

        $this->sendDisplayedForm('accept', [], 'csrf_accept_12', ['acceptancesubject' => 'Accepted', 'acceptancemessage' => 'Congratulations']);

        $mails = [];
        foreach ($this->insertsInto(T_LOGS) as [, $log]) {
            if ($log['ACTION'] === Episciences_Paper_Logger::CODE_MAIL_SENT) {
                $detail = json_decode((string)$log['DETAIL'], true, 512, JSON_THROW_ON_ERROR);
                self::assertIsArray($detail);
                $mails[] = $detail['mail'];
            }
        }
        $mails = array_values(array_filter($mails, static fn(array $mail): bool => str_contains((string)json_encode($mail['To'] ?? ''), 'reviewer@example.org')));

        self::assertCount(1, $mails);
        self::assertStringContainsString('#' . self::DOCID . ' - ', $mails[0]['Subject']);
        self::assertStringContainsString(APPLICATION_URL . '/paper/view/id/' . self::DOCID, $mails[0]['bodyHtml']);
    }

    public function testFinalVersionIsRequestedWhenTheJournalAllowsRevisionsAfterAcceptance(): void
    {
        [$action, $params, $tokenName, $fields] = iterator_to_array(self::decisionForms())['final version request'];

        $result = $this->sendDisplayedForm($action, $params, $tokenName, $fields);

        self::assertSame(self::LIST_URL, $result->redirectUrl());
        $this->assertNothingWritten();
        self::assertContains([AccessLog::ACCESS_REDIRECTED, 'final_version_request_not_allowed'], $this->loggedEvents());
    }

    public function testFinalVersionIsRequestedBySecretariesAndCopyEditors(): void
    {
        $this->settings = [Episciences_Review::SETTING_SYSTEM_PAPER_FINAL_DECISION_ALLOW_REVISION => '1'];
        $this->logInAs([Episciences_Acl::ROLE_EDITOR]);
        [$action, $params, $tokenName, $fields] = iterator_to_array(self::decisionForms())['final version request'];

        $result = $this->sendDisplayedForm($action, $params, $tokenName, $fields);

        self::assertSame('/administratepaper/assigned', $result->redirectUrl());
        $this->assertNothingWritten();
        self::assertContains([AccessLog::ACCESS_REDIRECTED, 'final_version_request_not_allowed'], $this->loggedEvents());
    }

    public function testXhrFinalVersionRequestOfAnEditorIsAnsweredForbidden(): void
    {
        $this->settings = [Episciences_Review::SETTING_SYSTEM_PAPER_FINAL_DECISION_ALLOW_REVISION => '1'];
        $this->logInAs([Episciences_Acl::ROLE_EDITOR]);
        [$action, $params, $tokenName, $fields] = iterator_to_array(self::decisionForms())['final version request'];

        $result = $this->send($action, $this->xhrPostRequest(self::displayedFormToken($tokenName) + $fields, false, ['id' => (string)self::DOCID] + $params));

        self::assertSame(403, $result->statusCode());
        self::assertNull($result->redirectUrl());
        $this->assertNothingWritten();
        self::assertContains([AccessLog::HTTP_FORBIDDEN, 'final_version_request_not_allowed'], $this->loggedEvents());
    }

    public function testCopyEditorAnswersTheFinalVersionRequestForm(): void
    {
        $this->settings = [Episciences_Review::SETTING_SYSTEM_PAPER_FINAL_DECISION_ALLOW_REVISION => '1'];
        $this->logInAs([Episciences_Acl::ROLE_COPY_EDITOR]);

        $result = $this->send('acceptedaskauhorfinalversion', $this->postRequest([], false, ['id' => (string)self::DOCID, 'type' => self::FINAL_VERSION]));

        // the request reached the form check
        self::assertSame(self::VIEW_URL, $result->redirectUrl());
    }

    public function testFinalVersionRequestIsTheOnlyDecisionOfItsForm(): void
    {
        $this->settings = [Episciences_Review::SETTING_SYSTEM_PAPER_FINAL_DECISION_ALLOW_REVISION => '1'];
        $this->logInAs([Episciences_Acl::ROLE_COPY_EDITOR]);
        [, $params, $tokenName, $fields] = iterator_to_array(self::decisions())['minor revision request'];

        $result = $this->sendDisplayedForm('acceptedaskauhorfinalversion', $params, $tokenName, $fields);

        self::assertSame(self::VIEW_URL, $result->redirectUrl());
        $this->assertNothingWritten();
    }

    /**
     * Copy editor (assigned or not), status of the paper, and whether they may publish it
     *
     * @return iterable<string, array{bool, int, bool}>
     */
    public static function publicationsByACopyEditor(): iterable
    {
        $approved = Episciences_Paper::STATUS_APPROVED_BY_AUTHOR_WAITING_FOR_FINAL_PUBLICATION;
        yield 'assigned copy editor, paper approved by its author' => [true, $approved, true];
        yield 'copy editor of other papers' => [false, $approved, false];
        yield 'assigned copy editor, paper not approved by its author' => [true, Episciences_Paper::STATUS_ACCEPTED, false];
    }

    #[DataProvider('publicationsByACopyEditor')]
    public function testCopyEditorPublishesTheApprovedPapersTheyCopyEdit(bool $assigned, int $status, bool $mayPublish): void
    {
        $this->settings = [Episciences_Review::SETTING_EDITORS_CAN_PUBLISH_PAPERS => '1'];
        $this->paperRow['STATUS'] = $status;
        $this->copyEditorUids = $assigned ? [self::UID] : [];
        $this->logInAs([Episciences_Acl::ROLE_COPY_EDITOR]);

        // without the form token: the request stops at the form check when it reaches it
        $result = $this->send('publish', $this->postRequest([], false, ['id' => (string)self::DOCID]));

        self::assertSame($mayPublish ? self::VIEW_URL : '/administratepaper/assigned/ce/1', $result->redirectUrl());
        self::assertSame([], $this->db->inserts());
        self::assertSame([], $this->db->updates());
        if (!$mayPublish) {
            self::assertContains([AccessLog::ACCESS_REDIRECTED, 'paper_permissions'], $this->loggedEvents());
        }
    }

    public function testXhrPublicationOfACopyEditorOfOtherPapersIsAnsweredForbidden(): void
    {
        $this->settings = [Episciences_Review::SETTING_EDITORS_CAN_PUBLISH_PAPERS => '1'];
        $this->paperRow['STATUS'] = Episciences_Paper::STATUS_APPROVED_BY_AUTHOR_WAITING_FOR_FINAL_PUBLICATION;
        $this->logInAs([Episciences_Acl::ROLE_COPY_EDITOR]);
        [, , $tokenName, $fields] = iterator_to_array(self::decisions())['publication'];

        $result = $this->send('publish', $this->xhrPostRequest(self::displayedFormToken($tokenName) + $fields, false, ['id' => (string)self::DOCID]));

        self::assertSame(403, $result->statusCode());
        self::assertNull($result->redirectUrl());
        $this->assertNothingWritten();
        self::assertContains([AccessLog::HTTP_FORBIDDEN, 'paper_permissions'], $this->loggedEvents());
        self::assertNotContains([AccessLog::ACCESS_REDIRECTED, 'paper_permissions'], $this->loggedEvents());
    }

    public function testEditorPublishesWhenTheJournalAllowsIt(): void
    {
        $this->settings = [Episciences_Review::SETTING_EDITORS_CAN_PUBLISH_PAPERS => '1'];
        $this->logInAs([Episciences_Acl::ROLE_EDITOR]);

        $result = $this->send('publish', $this->postRequest([], false, ['id' => (string)self::DOCID]));

        self::assertSame(self::VIEW_URL, $result->redirectUrl());
    }

    public function testFinalVersionFormRequestsTheFinalVersionWhateverTheType(): void
    {
        $this->settings = [Episciences_Review::SETTING_SYSTEM_PAPER_FINAL_DECISION_ALLOW_REVISION => '1'];
        $this->logInAs([Episciences_Acl::ROLE_COPY_EDITOR]);

        $result = $this->send('acceptedaskauhorfinalversion', $this->postRequest([], false, ['id' => (string)self::DOCID]));

        self::assertSame(self::VIEW_URL, $result->redirectUrl());
        self::assertSame([], self::takeFlashMessages(Ccsd_View_Helper_Message::MSG_ERROR), 'the type is not refused');
    }

    public function testRevisionRequestFormDoesNotRequestTheFinalVersion(): void
    {
        $this->settings = [Episciences_Review::SETTING_SYSTEM_PAPER_FINAL_DECISION_ALLOW_REVISION => '1'];
        $this->paperRow['STATUS'] = Episciences_Paper::STATUS_ACCEPTED;
        [, $params, $tokenName, $fields] = iterator_to_array(self::decisionForms())['final version request'];

        $result = $this->sendDisplayedForm('revision', $params, $tokenName, $fields);

        self::assertSame(self::VIEW_URL, $result->redirectUrl());
        self::assertSame(["Les modifications n'ont pas abouti : type incorrect !"], self::takeFlashMessages(Ccsd_View_Helper_Message::MSG_ERROR));
        $this->assertNothingWritten();
    }

    public function testCopyEditorRequestsTheFinalVersionOfAnAcceptedPaper(): void
    {
        $this->settings = [Episciences_Review::SETTING_SYSTEM_PAPER_FINAL_DECISION_ALLOW_REVISION => '1'];
        $this->paperRow['STATUS'] = Episciences_Paper::STATUS_ACCEPTED;
        $this->logInAs([Episciences_Acl::ROLE_COPY_EDITOR]);
        $this->casDb?->respondTo('/FROM `T_UTILISATEURS`/', [[
            'UID' => self::AUTHOR_UID,
            'USERNAME' => 'alovelace',
            'EMAIL' => 'ada.lovelace@example.org',
            'CIV' => '',
            'FIRSTNAME' => 'Ada',
            'MIDDLENAME' => '',
            'LASTNAME' => 'Lovelace',
            'TIME_REGISTERED' => '2026-01-01 00:00:00',
            'TIME_MODIFIED' => '2026-01-01 00:00:00',
            'VALID' => 1,
        ]]);
        [$action, $params, $tokenName, $fields] = iterator_to_array(self::decisionForms())['final version request'];

        $result = $this->sendDisplayedForm($action, $params, $tokenName, $fields);

        self::assertSame(self::VIEW_URL, $result->redirectUrl());
        $comments = array_values(array_filter($this->db->inserts(), static fn(array $insert): bool => $insert['table'] === T_PAPER_COMMENTS));
        self::assertCount(1, $comments);
        self::assertSame(Episciences_CommentsManager::TYPE_REVISION_REQUEST, (int)$comments[0]['values']['TYPE']);
        self::assertSame('Please send it', $comments[0]['values']['MESSAGE']);
        $statuses = array_column(array_filter($this->db->updates(), static fn(array $update): bool => $update['table'] === T_PAPERS), 'values');
        self::assertContains(
            Episciences_Paper::STATUS_ACCEPTED_WAITING_FOR_AUTHOR_FINAL_VERSION,
            array_map(static fn(array $bind): int => (int)($bind['STATUS'] ?? 0), $statuses)
        );
    }

    /**
     * Decision, roles of the user, journal settings, whether the user is an editor of the paper, page the user is sent to
     *
     * @return iterable<string, array{string, array<string, string>, list<string>, array<string, string>, bool, string}>
     */
    public static function decisionsOfTheEditorialStaff(): iterable
    {
        $editor = [Episciences_Acl::ROLE_EDITOR];
        $guestEditor = [Episciences_Acl::ROLE_GUEST_EDITOR];
        $canAccept = [Episciences_Review::SETTING_EDITORS_CAN_ACCEPT_PAPERS => '1'];
        $encapsulated = ['encapsulateEditors' => '1'] + $canAccept;
        $assignedList = '/administratepaper/assigned';
        $minor = ['type' => 'minor'];

        yield 'assigned editor, editors encapsulated' => ['accept', [], $editor, $encapsulated, true, self::VIEW_URL];
        yield 'editor of other papers, editors encapsulated' => ['accept', [], $editor, $encapsulated, false, $assignedList];
        yield 'assigned guest editor' => ['accept', [], $guestEditor, $canAccept, true, self::VIEW_URL];
        yield 'guest editor of other papers' => ['accept', [], $guestEditor, $canAccept, false, $assignedList];
        yield 'chief editor, decisions not allowed to editors' => ['accept', [], [Episciences_Acl::ROLE_CHIEF_EDITOR], [], false, self::VIEW_URL];
        yield 'editor, acceptance allowed to editors' => ['accept', [], $editor, $canAccept, false, self::VIEW_URL];
        yield 'editor, acceptance not allowed to editors' => ['accept', [], $editor, [], true, $assignedList];
        yield 'editor, refusal allowed to editors' => ['refuse', [], $editor, [Episciences_Review::SETTING_EDITORS_CAN_REJECT_PAPERS => '1'], false, self::VIEW_URL];
        yield 'editor, refusal not allowed to editors' => ['refuse', [], $editor, [], true, $assignedList];
        yield 'editor, revision request allowed to editors' => ['revision', $minor, $editor, [Episciences_Review::SETTING_EDITORS_CAN_ASK_PAPER_REVISIONS => '1'], false, self::VIEW_URL];
        yield 'editor, revision request not allowed to editors' => ['revision', $minor, $editor, [], true, $assignedList];
    }

    /**
     * @param array<string, string> $params
     * @param list<string> $roles
     * @param array<string, string> $settings
     */
    #[DataProvider('decisionsOfTheEditorialStaff')]
    public function testDecisionFollowsTheRolesAndTheJournalSettings(
        string $action,
        array $params,
        array $roles,
        array $settings,
        bool $assignedEditor,
        string $expectedUrl
    ): void {
        $this->settings = $settings;
        $this->editorUids = $assignedEditor ? [self::UID] : [];
        $this->logInAs($roles);

        // without the form token: a request that reaches the form check is sent back to the paper page
        $result = $this->send($action, $this->postRequest([], false, ['id' => (string)self::DOCID] + $params));

        self::assertSame($expectedUrl, $result->redirectUrl());
        self::assertSame([], $this->db->inserts());
        self::assertSame([], $this->db->updates());
        if ($expectedUrl !== self::VIEW_URL) {
            self::assertContains([AccessLog::HTTP_FORBIDDEN, 'paper_permissions'], $this->loggedEvents());
        }
    }

    // ------------------------------------------------------------------
    // Template chosen for a refusal, and its type, kept in the history of the paper
    // ------------------------------------------------------------------

    /** Accounts of the author and of the editor of the paper */
    private function givenAccounts(): void
    {
        $account = static fn(int $uid, string $firstName, string $lastName): array => [
            'UID' => $uid,
            'USERNAME' => strtolower($firstName),
            'EMAIL' => strtolower("$firstName.$lastName@example.org"),
            'CIV' => '',
            'FIRSTNAME' => $firstName,
            'MIDDLENAME' => '',
            'LASTNAME' => $lastName,
            'TIME_REGISTERED' => '2026-01-01 00:00:00',
            'TIME_MODIFIED' => '2026-01-01 00:00:00',
            'VALID' => 1,
        ];
        $this->casDb?->respondTo('/UID = ' . self::EDITOR_UID . '\b/', [$account(self::EDITOR_UID, 'Mary', 'Somerville')]);
        $this->casDb?->respondTo('/FROM `T_UTILISATEURS`/', [$account(self::AUTHOR_UID, 'Ada', 'Lovelace')]);
    }

    /**
     * Paper whose title and authors are read by the mails, main refusal template of the journal (id 70) and its variant (id 42)
     */
    private function givenRefusablePaper(?string $mainTemplateType = null): void
    {
        $this->givenAccounts();
        Zend_Registry::set('Zend_Locale', new Zend_Locale('en'));
        Zend_Registry::set('languages', ['en', 'fr']);
        $translator = Zend_Registry::get('Zend_Translate');
        $translator->addTranslation(['content' => ['custom_paper_refused_v42_tpl_name' => 'Out of scope'], 'locale' => 'en']);
        $translator->addTranslation(['content' => ['custom_paper_refused_v42_tpl_name' => 'Hors périmètre'], 'locale' => 'fr']);
        $this->paperRow['RECORD'] = '<record><metadata><oai_dc:dc xmlns:oai_dc="http://www.openarchives.org/OAI/2.0/oai_dc/" xmlns:dc="http://purl.org/dc/elements/1.1/">'
            . '<dc:title>Notes on the Analytical Engine</dc:title><dc:creator>Lovelace, Ada</dc:creator></oai_dc:dc></metadata></record>';
        $row = ['PARENTID' => 60, 'RVID' => RVID, 'RVCODE' => RVCODE, 'TYPE' => 'paper_final_decision'];
        $this->db->respondTo('/variant\.IS_VARIANT = 1.*variant\.ID = 42\b/s', [$row + ['ID' => 42, 'IS_VARIANT' => 1, 'KEY' => 'custom_paper_refused_v42', 'REFUSAL_TYPE' => 'desk_reject']]);
        $this->db->respondTo("/`KEY` = 'custom_paper_refused'/", [$row + ['ID' => 70, 'IS_VARIANT' => 0, 'KEY' => 'custom_paper_refused', 'REFUSAL_TYPE' => $mainTemplateType]]);
    }

    /**
     * Main template of the journal (type), posted choice, details kept in the log, whether the choice is reported
     *
     * @return iterable<string, array{?string, array<string, mixed>, array{refusal_type: ?string, template_key: ?string, template_id: ?int, template_name: ?array<string, string>}, bool}>
     */
    public static function refusalTemplates(): iterable
    {
        $main = ['refusal_type' => null, 'template_key' => 'custom_paper_refused', 'template_id' => 70, 'template_name' => null];
        $none = ['refusal_type' => null, 'template_key' => null, 'template_id' => null, 'template_name' => null];

        yield 'journal without variant' => [null, [], $main, false];
        yield 'main template' => [null, ['refusal_template_id' => ''], $main, false];
        yield 'main template with a type' => ['after_review', ['refusal_template_id' => ''], ['refusal_type' => 'after_review'] + $main, false];
        yield 'variant' => ['after_review', ['refusal_template_id' => '42'], ['refusal_type' => 'desk_reject', 'template_key' => 'custom_paper_refused_v42', 'template_id' => 42, 'template_name' => ['en' => 'Out of scope', 'fr' => 'Hors périmètre']], false];
        yield 'variant deleted or of another journal' => ['after_review', ['refusal_template_id' => '43'], $none, true];
        yield 'not an id' => ['after_review', ['refusal_template_id' => '42 OR 1=1'], $none, true];
        yield 'array' => ['after_review', ['refusal_template_id' => ['42']], $none, true];
    }

    /**
     * @param array<string, mixed> $choice
     * @param array{refusal_type: ?string, template_key: ?string, template_id: ?int, template_name: ?array<string, string>} $detail
     */
    #[DataProvider('refusalTemplates')]
    public function testRefusalKeepsItsTemplateAndItsType(?string $mainTemplateType, array $choice, array $detail, bool $isReported): void
    {
        $this->givenRefusablePaper($mainTemplateType);
        [$action, $params, $tokenName, $fields] = iterator_to_array(self::decisions())['refusal'];

        $result = $this->sendDisplayedForm($action, $params, $tokenName, $fields + $choice);

        self::assertSame(self::VIEW_URL, $result->redirectUrl());
        $statuses = array_column(array_filter($this->db->updates(), static fn(array $update): bool => $update['table'] === T_PAPERS), 'values');
        self::assertContains(Episciences_Paper::STATUS_REFUSED, array_map(static fn(array $bind): int => (int)($bind['STATUS'] ?? 0), $statuses));
        $logs = array_values(array_filter(
            $this->db->inserts(),
            static fn(array $insert): bool => $insert['table'] === T_LOGS && $insert['values']['ACTION'] === Episciences_Paper_Logger::CODE_STATUS
        ));
        self::assertCount(1, $logs);
        self::assertSame(['status' => Episciences_Paper::STATUS_REFUSED] + $detail, json_decode((string)$logs[0]['values']['DETAIL'], true));
        self::assertSame($isReported, in_array([AccessLog::NOT_FOUND_MASKED, 'template_not_in_journal'], $this->loggedEvents(), true));
    }

    /**
     * Language of the editorial team, posted choice of template, subject and text of the notification
     *
     * @return iterable<string, array{string, array<string, string>, string, string}>
     */
    public static function refusalNotifications(): iterable
    {
        $texts = [
            'en' => ['An article has just been rejected', 'A new paper has been rejected: #12 - Notes on the Analytical Engine.'],
            'fr' => ['Un article vient d\'être refusé', "L'article (#12 - Notes on the Analytical Engine) vient d'être refusé."],
        ];
        foreach ($texts as $language => [$subject, $text]) {
            yield "$language, main template" => [$language, ['refusal_template_id' => ''], $subject, $text];
            yield "$language, variant" => [$language, ['refusal_template_id' => '42'], $subject, $text];
            yield "$language, variant not found" => [$language, ['refusal_template_id' => '43'], $subject, $text];
        }
    }

    /**
     * @param array<string, string> $choice
     */
    #[DataProvider('refusalNotifications')]
    public function testRefusalNotifiesTheEditorialTeamWhateverTheTemplate(string $language, array $choice, string $subject, string $text): void
    {
        $this->givenRefusablePaper('after_review');
        $this->db->respondTo("/`KEY` = 'paper_refused_editors_copy'/", [
            ['ID' => 61, 'PARENTID' => null, 'IS_VARIANT' => 0, 'RVID' => null, 'RVCODE' => null, 'KEY' => 'paper_refused_editors_copy', 'TYPE' => 'paper_final_decision', 'REFUSAL_TYPE' => null],
        ]);
        $this->editorUids = [self::EDITOR_UID];
        $user = $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $user->setEmail('grace.hopper@example.org');
        $user->setScreenName('Grace Hopper');
        $user->setLangueid($language);
        [$action, $params, $tokenName, $fields] = iterator_to_array(self::decisions())['refusal'];

        $this->sendDisplayedForm($action, $params, $tokenName, $fields + $choice);

        $mails = array_column(array_filter($this->db->inserts(), static fn(array $insert): bool => $insert['table'] === T_MAIL_LOG), 'values');
        self::assertCount(2, $mails, 'the author, then the editorial team');
        [$authorMail, $teamMail] = $mails;

        self::assertStringContainsString('ada.lovelace@example.org', (string)$authorMail['TO']);
        self::assertSame(['Refused', 'Sorry'], [$authorMail['SUBJECT'], $authorMail['CONTENT']], 'the text sent is the one of the form');

        self::assertStringContainsString('grace.hopper@example.org', (string)$teamMail['TO'], 'the user who took the decision');
        self::assertStringContainsString('mary.somerville@example.org', (string)$teamMail['CC'], 'the editor of the paper');
        self::assertStringNotContainsString('ada.lovelace@example.org', $teamMail['TO'] . $teamMail['CC'] . $teamMail['BCC'], 'the author is not notified as the team is');
        self::assertSame(RVCODE . ' #' . self::DOCID . ' - ' . $subject, $teamMail['SUBJECT']);

        $content = (string)$teamMail['CONTENT'];
        self::assertStringContainsString($text, strip_tags($content));
        self::assertStringContainsString('Grace Hopper', $content);
        // From the command line, UrlBuilder gives this path, without a host as it has no journal options here
        self::assertStringContainsString('href="/administratepaper/view/id/' . self::DOCID . '"', $content);
        self::assertStringNotContainsString('%%', $content, 'every tag has its value');
        // Neither the message sent to the author nor the type of refusal, kept in the history only
        self::assertDoesNotMatchRegularExpression('/Sorry|desk.reject|after.review|évaluation/iu', $content);
    }

    /**
     * The names and the title are shown as text by the mail editor, whether the editor keeps the main template or
     * chooses a variant; the subject is plain text.
     */
    public function testNamesAndTitleAreTextInTheMainTemplateAndItsVariants(): void
    {
        $title = 'Sets where a < b & c > d';
        $name = "Ada O'Brien & Co";
        $shownTitle = 'Sets where a &lt; b &amp; c &gt; d';
        $this->givenRefusablePaper();
        $this->paperRow['RECORD'] = str_replace('Notes on the Analytical Engine', htmlspecialchars($title), (string)$this->paperRow['RECORD']);
        Zend_Registry::get('Zend_Translate')->addTranslation(['content' => ['custom_paper_refused_v42_mail_subject' => '%%ARTICLE_TITLE%% is out of scope'], 'locale' => 'en']);
        $row = ['TYPE' => 'paper_final_decision', 'REFUSAL_TYPE' => null];
        $this->db->respondTo('/variant\.IS_VARIANT = 1/', [$row + ['ID' => 42, 'PARENTID' => 60, 'IS_VARIANT' => 1, 'RVID' => RVID, 'RVCODE' => RVCODE, 'KEY' => 'custom_paper_refused_v42']]);
        $this->db->respondTo("/`KEY` IN \\('.*'paper_refused'/", [$row + ['ID' => 60, 'PARENTID' => null, 'IS_VARIANT' => 0, 'RVID' => null, 'RVCODE' => null, 'KEY' => 'paper_refused']]);
        $paper = Episciences_PapersManager::get(self::DOCID, false, RVID);
        self::assertInstanceOf(Episciences_Paper::class, $paper);
        $contributor = new Episciences_User(['UID' => self::AUTHOR_UID]);
        $contributor->setLangueid('en');
        $contributor->setScreenName('Ada');
        $contributor->setFirstname('Ada');
        $contributor->setLastname("O'Brien & Co");

        $templates = self::withVariantText(
            '<p>Dear %%RECIPIENT_FULL_NAME%%, %%ARTICLE_TITLE%% is out of scope</p>',
            static fn(): array => Episciences_PapersManager::getStatusFormsTemplates($paper, $contributor, [])
        );

        self::assertStringContainsString($shownTitle, $templates['refuse']['body']);
        self::assertStringNotContainsString($title, $templates['refuse']['body']);
        self::assertCount(1, $templates['refuse']['variants']);
        [$variant] = $templates['refuse']['variants'];
        self::assertSame('<p>Dear ' . htmlspecialchars($name, ENT_QUOTES) . ", $shownTitle is out of scope</p>", $variant['body']);
        self::assertSame("$title is out of scope", $variant['subject']);
    }

    /**
     * Runs the callback while the journal has a text, in English, for the variant 42
     *
     * @param callable(): array<string, array<string, mixed>> $callback
     * @return array<string, array<string, mixed>>
     */
    private static function withVariantText(string $body, callable $callback): array
    {
        $root = rtrim((new Episciences_Mail_Template())->getReviewTranslationsFolder(), '/');
        $file = $root . '/en/emails/custom_paper_refused_v42.phtml';
        self::assertFileDoesNotExist($file);
        $createdFolders = array_filter([$root, "$root/en", "$root/en/emails"], static fn(string $folder): bool => !is_dir($folder));
        array_map(mkdir(...), $createdFolders);
        file_put_contents($file, $body);
        try {
            return $callback();
        } finally {
            unlink($file);
            array_map(rmdir(...), array_reverse($createdFolders));
        }
    }
}
