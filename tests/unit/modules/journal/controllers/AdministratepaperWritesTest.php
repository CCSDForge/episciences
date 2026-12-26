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
use Episciences_Reviewer;
use Episciences_User_AssignmentsManager;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Zend_Controller_Action_HelperBroker;
use Zend_Controller_Front;
use Zend_Controller_Request_HttpTestCase;
use Zend_Db_Adapter_Abstract;
use unit\library\Episciences\Security\SecurityLogCaptureTrait;
use unit\modules\ControllerTestCase;
use unit\modules\support\DispatchResult;
use unit\modules\support\RecordingDbAdapter;

require_once dirname(__DIR__, 3) . '/library/Episciences/Security/SecurityLogCaptureTrait.php';

/**
 * Paper management endpoints changing a paper, its DOI, its reviewers or its editors,
 * called with papers and assignments in various situations.
 */
final class AdministratepaperWritesTest extends ControllerTestCase
{
    use SecurityLogCaptureTrait;

    private const int DOCID = 12;
    private const int AUTHOR_UID = 99;
    private const int OTHER_RVID = 9999;
    private const string DOI = '10.1234/unit.12';

    private ?Zend_Db_Adapter_Abstract $previousCasAdapter = null;

    #[\Override]
    public static function setUpBeforeClass(): void
    {
        self::loadController('journal', 'AdministratepaperController');
    }

    #[\Override]
    protected function setUp(): void
    {
        Episciences_User_AssignmentsManager::setCachePool(new ArrayAdapter(0, false));
        // Accounts are only found in the account cache (givenReviewerAccount()), never in a real CAS database
        $casDb = new RecordingDbAdapter();
        $casDb->respondTo('/^DESCRIBE `T_UTILISATEURS`/', array_map(
            static fn(string $column): array => ['Field' => $column, 'Type' => 'varchar(255)', 'Null' => 'YES', 'Key' => $column === 'UID' ? 'PRI' : '', 'Default' => null, 'Extra' => ''],
            ['UID', 'USERNAME', 'EMAIL', 'CIV', 'FIRSTNAME', 'MIDDLENAME', 'LASTNAME', 'TIME_REGISTERED', 'TIME_MODIFIED', 'VALID']
        ));
        $this->previousCasAdapter = self::casAdapter($casDb);
        // The view is shared by the dispatched actions: no variable of a previous test is read
        Zend_Controller_Action_HelperBroker::getStaticHelper('viewRenderer')->view?->clearVars();
        // The mails and logs link to the pages of the site
        $router = Zend_Controller_Front::getInstance()->getRouter();
        if (!$router->hasRoute('default')) {
            $router->addDefaultRoutes();
        }
    }

    #[\Override]
    protected function tearDown(): void
    {
        Episciences_User_AssignmentsManager::setCachePool(new ArrayAdapter(0, false));
        self::accountCache([]);
        self::casAdapter($this->previousCasAdapter);
    }

    /**
     * Replaces the adapter of the CAS database, returns the previous one
     */
    private static function casAdapter(?Zend_Db_Adapter_Abstract $adapter): ?Zend_Db_Adapter_Abstract
    {
        $property = new \ReflectionProperty(Ccsd_Db_Adapter_Cas::class, 'cas_adapter');
        $previous = $property->getValue();
        $property->setValue(null, $adapter);

        return $previous instanceof Zend_Db_Adapter_Abstract ? $previous : null;
    }

    /**
     * Request-level cache of the accounts of the CAS database: an account in it is found without query
     *
     * @param array<int, array<string, mixed>> $accounts accounts by UID
     */
    private static function accountCache(array $accounts): void
    {
        (new \ReflectionProperty(Ccsd_User_Models_UserMapper::class, '_cache'))->setValue(null, $accounts);
    }

    private function givenReviewerAccount(int $uid, string $email): void
    {
        self::accountCache([$uid => [
            'UID' => $uid,
            'USERNAME' => 'reviewer',
            'EMAIL' => $email,
            'CIV' => '',
            'FIRSTNAME' => 'Ada',
            'MIDDLENAME' => '',
            'LASTNAME' => 'Lovelace',
            'TIME_REGISTERED' => '2026-01-01 00:00:00',
            'TIME_MODIFIED' => '2026-01-01 00:00:00',
            'VALID' => 1,
        ]]);
    }

    private function givenTmpAccount(int $id): void
    {
        $this->db->respondTo('/FROM `USER_TMP`/', [['ID' => $id, 'EMAIL' => 'tmp-account@example.org', 'FIRSTNAME' => 'Tem', 'LASTNAME' => 'Porary', 'LANG' => 'en']]);
    }

    /**
     * A temporary account already invited as a reviewer by this journal
     */
    private function givenTmpReviewerOfTheJournal(int $id): void
    {
        $this->db->respondTo('/FROM `USER_ASSIGNMENT`.*TMP_USER = 1/s', [['ONE' => 1]]);
        $this->givenTmpAccount($id);
    }

    /**
     * Recipients of the mails logged on the paper
     *
     * @return list<mixed>
     */
    private function loggedMailRecipients(): array
    {
        $recipients = [];
        foreach ($this->db->inserts() as $insert) {
            $detail = json_decode((string)($insert['values']['DETAIL'] ?? ''), true);
            if (is_array($detail) && isset($detail['mail']['To'])) {
                $recipients[] = $detail['mail']['To'];
            }
        }

        return $recipients;
    }

    // ------------------------------------------------------------------
    // Fixtures
    // ------------------------------------------------------------------

    /**
     * The paper is only found by the queries that are not restricted to another journal than its own
     *
     * @param array<string, mixed> $columns
     * @param array<string, mixed> $journalSettings
     */
    private function givenPaper(int $rvid = RVID, array $columns = [], array $journalSettings = []): void
    {
        $this->givenJournal($journalSettings);
        $row = array_merge([
            'DOCID' => self::DOCID,
            'PAPERID' => self::DOCID,
            'RVID' => $rvid,
            'VID' => 0,
            'SID' => 0,
            'UID' => self::AUTHOR_UID,
            'STATUS' => Episciences_Paper::STATUS_ACCEPTED,
            'VERSION' => 1,
            'IDENTIFIER' => '1234',
            'REPOID' => 1,
            'FLAG' => 'submitted',
            'WHEN' => '2026-01-01 00:00:00',
            'SUBMISSION_DATE' => '2026-01-01 00:00:00',
            'MODIFICATION_DATE' => '2026-01-01 00:00:00',
        ], $columns);

        $this->db->respondTo('/FROM `PAPERS`/', static function (string $sql) use ($row, $rvid): array {
            $scopedRvid = preg_match('/\bRVID = (\d+)/', $sql, $matches) === 1 ? (int)$matches[1] : null;

            return $scopedRvid === null || $scopedRvid === $rvid ? [$row] : [];
        });
    }

    private function logInAsSecretary(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
    }

    private function assertNothingWritten(): void
    {
        self::assertSame([], $this->db->inserts());
        self::assertSame([], $this->db->updates());
        self::assertSame([], $this->db->deletes());
    }

    private function assertRefused(DispatchResult $result, int $status): void
    {
        self::assertSame($status, $result->statusCode());
        self::assertSame('', $result->body());
        self::assertNull($result->redirectUrl());
        $this->assertNothingWritten();
    }

    /**
     * A refused page request sends the user back to their papers with a message, nothing is written
     */
    private function assertSentBackToThePapers(DispatchResult $result, string $message): void
    {
        self::assertSame('/administratepaper/list', $result->redirectUrl());
        $flash = Zend_Controller_Action_HelperBroker::getStaticHelper('FlashMessenger');
        self::assertContains($message, $flash->setNamespace(Ccsd_View_Helper_Message::MSG_ERROR)->getCurrentMessages());
        $flash->clearCurrentMessages();
        $this->assertNothingWritten();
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

    // ------------------------------------------------------------------
    // DOI
    // ------------------------------------------------------------------

    /**
     * DOI endpoints with the fields posted by their script for the paper
     *
     * @return iterable<string, array{string, array<string, string>}>
     */
    public static function doiEndpoints(): iterable
    {
        yield 'savedoi' => ['savedoi', ['docid' => (string)self::DOCID, 'paperid' => (string)self::DOCID, 'doi' => self::DOI]];
        yield 'ajaxrequestremovedoi' => ['ajaxrequestremovedoi', ['docId' => (string)self::DOCID, 'paperId' => (string)self::DOCID, 'doi' => self::DOI]];
        yield 'ajaxrequestnewdoi' => ['ajaxrequestnewdoi', ['docid' => (string)self::DOCID]];
    }

    /**
     * @param array<string, string> $post
     */
    private function dispatchDoi(string $action, array $post): DispatchResult
    {
        return $this->dispatch(AdministratepaperController::class, $action, $this->xhrPostRequest($post, true));
    }

    /**
     * A DOI queue entry exists for the paper
     */
    private function givenDoiQueue(): void
    {
        $this->db->respondTo('/FROM `doi_queue`/i', [['id_doi_queue' => 3, 'paperid' => self::DOCID, 'doi_status' => 'assigned']]);
    }

    /**
     * @param array<string, string> $post
     */
    #[DataProvider('doiEndpoints')]
    public function testDoiOfAPaperOfAnotherJournal(string $action, array $post): void
    {
        $this->logInAsSecretary();
        $this->givenPaper(self::OTHER_RVID);
        $this->givenDoiQueue();

        $result = $this->dispatchDoi($action, $post);

        $this->assertRefused($result, 404);
        self::assertSame([[AccessLog::NOT_FOUND_MASKED, 'paper_not_in_journal']], $this->loggedEvents());
    }

    /**
     * @param array<string, string> $post
     */
    #[DataProvider('doiEndpoints')]
    public function testDoiOfAnUnassignedPaperForAGuestEditor(string $action, array $post): void
    {
        $this->logInAs([Episciences_Acl::ROLE_GUEST_EDITOR]);
        $this->givenPaper();
        $this->givenDoiQueue();

        $result = $this->dispatchDoi($action, $post);

        $this->assertRefused($result, 403);
        self::assertContains([AccessLog::HTTP_FORBIDDEN, 'paper_permissions'], $this->loggedEvents());
    }

    /**
     * @return iterable<string, array{string, array<string, string>}>
     */
    public static function doiEndpointsWithAPaperId(): iterable
    {
        yield 'savedoi' => ['savedoi', ['docid' => (string)self::DOCID, 'paperid' => '13', 'doi' => self::DOI]];
        yield 'ajaxrequestremovedoi' => ['ajaxrequestremovedoi', ['docId' => (string)self::DOCID, 'paperId' => '13', 'doi' => self::DOI]];
    }

    /**
     * @param array<string, string> $post
     */
    #[DataProvider('doiEndpointsWithAPaperId')]
    public function testDoiWithAPaperIdOfAnotherPaper(string $action, array $post): void
    {
        $this->logInAsSecretary();
        $this->givenPaper();
        $this->givenDoiQueue();

        $result = $this->dispatchDoi($action, $post);

        $this->assertRefused($result, 400);
        self::assertSame([[AccessLog::HTTP_FORBIDDEN, 'doi_paper_mismatch', self::DOCID]], $this->loggedEvents('reason', 'docid'));
    }

    public function testDoiSavedBySecretary(): void
    {
        $this->logInAsSecretary();
        $this->givenPaper();

        $result = $this->dispatchDoi('savedoi', ['docid' => (string)self::DOCID, 'paperid' => (string)self::DOCID, 'doi' => self::DOI]);

        self::assertSame(200, $result->statusCode());
        self::assertSame(['success' => true, 'doi' => self::DOI, 'error' => ''], $result->json());
        $updates = $this->db->updates();
        self::assertSame(T_PAPERS, $updates[0]['table']);
        self::assertSame(['DOI' => self::DOI], $updates[0]['values']);
        self::assertSame(['PAPERID = ?' => self::DOCID], $updates[0]['where']);
        self::assertSame([], $this->loggedEvents());
    }

    public function testDoiRemovedBySecretary(): void
    {
        $this->logInAsSecretary();
        $this->givenPaper();
        $this->givenDoiQueue();

        $result = $this->dispatchDoi('ajaxrequestremovedoi', ['docId' => (string)self::DOCID, 'paperId' => (string)self::DOCID, 'doi' => self::DOI]);

        self::assertSame(200, $result->statusCode());
        self::assertSame(['success' => true, 'error' => ''], $result->json());
        self::assertSame(['paperid = ?' => self::DOCID], $this->db->deletes()[0]['where']);
        self::assertSame(['DOI' => ''], $this->db->updates()[0]['values']);
        self::assertSame(['PAPERID = ?' => self::DOCID], $this->db->updates()[0]['where']);
    }

    // ------------------------------------------------------------------
    // Reviewer invitation
    // ------------------------------------------------------------------

    /**
     * Invitation form posted for the paper, with its form token
     *
     * @param array<string, string> $fields
     */
    private function invitationRequest(bool $xhr, array $fields = []): Zend_Controller_Request_HttpTestCase
    {
        $post = array_merge([
            'csrf_token' => $this->requestToken(),
            'referer' => '/administratepaper/view?id=' . self::DOCID,
            'reviewer' => json_encode([
                'id' => 77,
                'invitation_type' => 1,
                'email' => 'reviewer@example.org',
                'full_name' => 'Reviewer',
                'firstname' => 'Re',
                'lastname' => 'Viewer',
                'locale' => 'en',
            ], JSON_THROW_ON_ERROR),
            'deadline' => '2026-03-01',
            'subject' => 'Invitation',
            'body' => 'Would you review this paper?',
        ], $fields);
        $params = ['docid' => (string)self::DOCID];

        return $xhr ? $this->xhrPostRequest($post, false, $params) : $this->postRequest($post, false, $params);
    }

    public function testReviewerInvitationForAPaperOfAnotherJournal(): void
    {
        $this->logInAsSecretary();
        $this->givenPaper(self::OTHER_RVID);

        $result = $this->dispatch(AdministratepaperController::class, 'savereviewerinvitation', $this->invitationRequest(true));

        $this->assertRefused($result, 404);
        self::assertSame([[AccessLog::NOT_FOUND_MASKED, 'paper_not_in_journal']], $this->loggedEvents());
    }

    public function testReviewerInvitationFormForAPaperOfAnotherJournal(): void
    {
        $this->logInAsSecretary();
        $this->givenPaper(self::OTHER_RVID);

        $result = $this->dispatch(AdministratepaperController::class, 'savereviewerinvitation', $this->invitationRequest(false));

        $this->assertSentBackToThePapers($result, 'Le document demandé n’existe pas.');
    }

    public function testReviewerInvitationForAnUnassignedPaperForAGuestEditor(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_GUEST_EDITOR]);
        $this->givenPaper();

        $result = $this->dispatch(AdministratepaperController::class, 'savereviewerinvitation', $this->invitationRequest(true));

        $this->assertRefused($result, 403);
        self::assertContains([AccessLog::HTTP_FORBIDDEN, 'paper_permissions'], $this->loggedEvents());
    }

    public function testReviewerInvitationForTheirOwnPaper(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY, Episciences_Acl::ROLE_AUTHOR], self::AUTHOR_UID);
        $this->givenPaper();

        $result = $this->dispatch(AdministratepaperController::class, 'savereviewerinvitation', $this->invitationRequest(true));

        $this->assertRefused($result, 403);
        self::assertContains([AccessLog::HTTP_FORBIDDEN, 'own_submission'], $this->loggedEvents());
    }

    public function testExpiredReviewerInvitationFormOfAnUnassignedPaperForAGuestEditor(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_GUEST_EDITOR]);
        $this->givenPaper();

        $request = $this->invitationRequest(true, ['csrf_token' => 'expired-token']);
        $result = $this->dispatch(AdministratepaperController::class, 'savereviewerinvitation', $request);

        // Refused for the paper, not told that the form expired
        $this->assertRefused($result, 403);
        self::assertContains([AccessLog::HTTP_FORBIDDEN, 'paper_permissions'], $this->loggedEvents());
        self::assertSame([], self::takeFlashMessages(Ccsd_View_Helper_Message::MSG_ERROR));
    }

    public function testExpiredReviewerInvitationFormKeepsOnlyARefererOfTheSite(): void
    {
        $this->logInAsSecretary();
        // The invitation page is displayed again: it is built from the metadata of the paper and the rating deadline
        $this->givenPaper(RVID, ['RECORD' => '<record><metadata><oai_dc:dc xmlns:oai_dc="http://www.openarchives.org/OAI/2.0/oai_dc/" xmlns:dc="http://purl.org/dc/elements/1.1/">'
            . '<dc:title>Paper title</dc:title></oai_dc:dc></metadata></record>'], ['rating_deadline' => '1 month']);
        $request = $this->invitationRequest(false, ['csrf_token' => 'expired-token', 'referer' => 'https://example.org/']);

        $result = $this->dispatch(AdministratepaperController::class, 'savereviewerinvitation', $request);

        self::assertContains([AccessLog::CSRF_FAILED, AccessLog::REASON_CSRF_MISMATCH], $this->loggedEvents());
        self::assertNull($result->redirectUrl());
        // The page the invitation goes back to once sent is not the external address
        self::assertSame('/administratepaper/list', $result->view?->referer);
        self::assertNotSame([], self::takeFlashMessages(Ccsd_View_Helper_Message::MSG_ERROR));
        $this->assertNothingWritten();
    }

    public function testReviewerInvitationBySecretary(): void
    {
        $this->logInAsSecretary();
        $this->givenPaper(RVID, [], ['invitation_deadline' => '1 month']);
        $this->givenReviewerAccount(77, 'account@example.org');

        $result = $this->dispatch(AdministratepaperController::class, 'savereviewerinvitation', $this->invitationRequest(false, ['referer' => '//example.org/']));

        self::assertSame('/administratepaper/view?id=' . self::DOCID, $result->redirectUrl(), 'a referer of another site is ignored');
        self::assertSame(['Votre invitation a bien été envoyée.'], self::takeFlashMessages('success'));
        $assignments = array_values(array_filter(
            $this->db->inserts(),
            static fn(array $insert): bool => $insert['table'] === T_ASSIGNMENTS
        ));
        self::assertSame(self::DOCID, (int)$assignments[0]['values']['ITEMID']);
        self::assertSame(77, (int)$assignments[0]['values']['UID']);
        self::assertSame(RVID, (int)$assignments[0]['values']['RVID']);
        self::assertContains(['Ada Lovelace <account@example.org>'], $this->loggedMailRecipients(), 'the invitation goes to the address of the account, not the posted one');
        self::assertNotContains(['Reviewer <reviewer@example.org>'], $this->loggedMailRecipients());
        self::assertSame([], $this->loggedEvents());
    }

    /**
     * The mail editor escapes the text it shows once (a name prefilled by the invitation window, or typed):
     * the sent invitation shows it as written, never as live HTML
     */
    public function testReviewerInvitationKeepsTheTextOfTheMailEditor(): void
    {
        $this->logInAsSecretary();
        $this->givenPaper(RVID, [], ['invitation_deadline' => '1 month']);
        $this->givenReviewerAccount(77, 'account@example.org');

        $this->dispatch(AdministratepaperController::class, 'savereviewerinvitation', $this->invitationRequest(false, [
            'body' => '<p>Dear &lt;img src=x onerror=alert(1)&gt; O\'Brien &amp; Co,</p>',
        ]));

        $contents = array_values(array_map(
            static fn(array $insert): string => (string)$insert['values']['CONTENT'],
            array_filter($this->db->inserts(), static fn(array $insert): bool => $insert['table'] === T_MAIL_LOG)
        ));
        self::assertCount(1, $contents);
        // the mail file holds the logged body escaped once, the sender decodes it twice
        $dom = new \DOMDocument();
        $dom->loadHTML('<?xml encoding="UTF-8"><body>' . htmlspecialchars_decode($contents[0]) . '</body>', LIBXML_NOERROR);
        $paragraph = $dom->getElementsByTagName('p')->item(0);
        self::assertNotNull($paragraph);
        self::assertSame(1, $paragraph->childNodes->length, 'no element injected in the invitation');
        self::assertSame("Dear <img src=x onerror=alert(1)> O'Brien & Co,", $paragraph->textContent);
    }

    public function testReviewerInvitationToAnUnknownAccount(): void
    {
        $this->logInAsSecretary();
        $this->givenPaper(RVID, [], ['invitation_deadline' => '1 month']);

        $result = $this->dispatch(AdministratepaperController::class, 'savereviewerinvitation', $this->invitationRequest(false, [
            'reviewer' => json_encode(['id' => 404404, 'invitation_type' => 1, 'email' => 'reviewer@example.org', 'full_name' => 'Reviewer'], JSON_THROW_ON_ERROR),
        ]));

        self::assertSame('/administratepaper/view?id=' . self::DOCID, $result->redirectUrl());
        self::assertSame(["Ce compte n'existe pas."], self::takeFlashMessages(Ccsd_View_Helper_Message::MSG_ERROR));
        self::assertSame([], $this->db->inserts(), 'no assignment nor mail for an unknown account');
    }

    /**
     * @return iterable<string, array{mixed, mixed}>
     */
    public static function postedReviewersThatAreNotOne(): iterable
    {
        yield 'decimal id' => [77.0, 3];
        yield 'boolean id' => [true, 3];
        yield 'list of ids' => [[77, 78], 3];
        yield 'decimal string id' => ['0.0', 3];
        yield 'text id' => ['abc', 3];
        yield 'id followed by text' => ['77abc', 3];
        yield 'negative id' => [-77, 3];
        yield 'unknown invitation type' => [77, 4];
        yield 'invitation type followed by text' => [77, '3abc'];
        yield 'decimal invitation type' => [77, 3.5];
        yield 'no invitation type' => [77, null];
    }

    #[DataProvider('postedReviewersThatAreNotOne')]
    public function testReviewerInvitationWhoseReviewerIsNotOne(mixed $id, mixed $invitationType): void
    {
        $this->logInAsSecretary();
        $this->givenPaper(RVID, [], ['invitation_deadline' => '1 month']);
        $this->givenReviewerAccount(77, 'account@example.org');
        $this->givenTmpReviewerOfTheJournal(77);

        $result = $this->dispatch(AdministratepaperController::class, 'savereviewerinvitation', $this->invitationRequest(false, [
            'reviewer' => json_encode(['id' => $id, 'invitation_type' => $invitationType, 'email' => 'reviewer@example.org', 'full_name' => 'Reviewer', 'firstname' => 'Re', 'lastname' => 'Viewer', 'locale' => 'en'], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION),
        ]));

        self::assertSame('/administratepaper/view?id=' . self::DOCID, $result->redirectUrl());
        self::assertSame(["Ce compte n'existe pas."], self::takeFlashMessages(Ccsd_View_Helper_Message::MSG_ERROR));
        self::assertSame([], $this->db->inserts(), 'no account, assignment nor mail for a reviewer that is not one');
    }

    public function testReviewerInvitationToATemporaryAccountOfAnotherJournal(): void
    {
        $this->logInAsSecretary();
        $this->givenPaper(RVID, [], ['invitation_deadline' => '1 month']);
        $this->givenTmpAccount(77);

        $result = $this->dispatch(AdministratepaperController::class, 'savereviewerinvitation', $this->invitationRequest(false, [
            'reviewer' => json_encode(['id' => 77, 'invitation_type' => 3, 'email' => 'reviewer@example.org', 'full_name' => 'Reviewer', 'locale' => 'en'], JSON_THROW_ON_ERROR),
        ]));

        self::assertSame('/administratepaper/view?id=' . self::DOCID, $result->redirectUrl());
        self::assertSame(["Ce compte n'existe pas."], self::takeFlashMessages(Ccsd_View_Helper_Message::MSG_ERROR));
        self::assertSame([], $this->db->inserts(), 'a temporary account is only invited again by a journal that invited it');
    }

    public function testReviewerInvitationToAnExistingTemporaryAccount(): void
    {
        $this->logInAsSecretary();
        $this->givenPaper(RVID, [], ['invitation_deadline' => '1 month']);
        $this->givenTmpReviewerOfTheJournal(77);

        $this->dispatch(AdministratepaperController::class, 'savereviewerinvitation', $this->invitationRequest(false, [
            'reviewer' => json_encode(['id' => '77', 'invitation_type' => 3, 'email' => 'reviewer@example.org', 'full_name' => 'Reviewer', 'locale' => 'en'], JSON_THROW_ON_ERROR),
        ]));

        self::assertSame(['Votre invitation a bien été envoyée.'], self::takeFlashMessages('success'));
        self::assertContains(['Tem Porary <tmp-account@example.org>'], $this->loggedMailRecipients());
    }

    public function testReviewerInvitationToANewTemporaryAccount(): void
    {
        $this->logInAsSecretary();
        $this->givenPaper(RVID, [], ['invitation_deadline' => '1 month']);

        $this->dispatch(AdministratepaperController::class, 'savereviewerinvitation', $this->invitationRequest(false, [
            'reviewer' => json_encode(['id' => 0, 'invitation_type' => 3, 'email' => 'new@example.org', 'full_name' => 'New Reviewer', 'firstname' => 'New', 'lastname' => 'Reviewer', 'locale' => 'en'], JSON_THROW_ON_ERROR),
        ]));

        self::assertSame(['Votre invitation a bien été envoyée.'], self::takeFlashMessages('success'));
        self::assertContains(['New Reviewer <new@example.org>'], $this->loggedMailRecipients(), 'a new temporary account is invited at the posted address');
    }

    public function testNamesOfANewTemporaryAccountAreTrimmed(): void
    {
        $this->logInAsSecretary();
        $this->givenPaper(RVID, [], ['invitation_deadline' => '1 month']);

        $this->dispatch(AdministratepaperController::class, 'savereviewerinvitation', $this->invitationRequest(false, [
            'reviewer' => json_encode(['id' => 0, 'invitation_type' => 3, 'email' => 'new@example.org', 'full_name' => " New Reviewer\t", 'firstname' => ' New', 'lastname' => "Reviewer\t", 'locale' => 'en'], JSON_THROW_ON_ERROR),
        ]));

        self::assertSame(['Votre invitation a bien été envoyée.'], self::takeFlashMessages('success'));
        self::assertContains(['New Reviewer <new@example.org>'], $this->loggedMailRecipients());
        $accounts = array_values(array_filter(
            array_column($this->db->inserts(), 'values'),
            static fn(array $values): bool => isset($values['LASTNAME'])
        ));
        self::assertCount(1, $accounts);
        self::assertSame(['New', 'Reviewer'], [$accounts[0]['FIRSTNAME'], $accounts[0]['LASTNAME']]);
    }

    // ------------------------------------------------------------------
    // Reviewer assignments
    // ------------------------------------------------------------------

    /**
     * Reviewer assignment 5 of the paper, with its cancelled invitation 3
     */
    private function givenReviewerAssignment(int $rvid, int $tmpUser = 0, string $roleId = Episciences_Acl::ROLE_REVIEWER): void
    {
        $this->db->respondTo('/FROM `USER_ASSIGNMENT` WHERE \\(ID = /', [[
            'ID' => 5,
            'ITEMID' => self::DOCID,
            'ITEM' => 'paper',
            'UID' => 77,
            'TMP_USER' => $tmpUser,
            'ROLEID' => $roleId,
            'STATUS' => 'pending',
            'RVID' => $rvid,
            'WHEN' => '2026-01-01 00:00:00',
            'DEADLINE' => '2026-02-01 00:00:00',
            'INVITATION_ID' => 3,
        ]]);
        $this->db->respondTo('/FROM `USER_INVITATION`/', [['ID' => 3, 'AID' => 5, 'STATUS' => 'cancelled', 'SENDER_UID' => 1, 'SENDING_DATE' => '2026-01-01 00:00:00', 'EXPIRATION_DATE' => '2026-02-01 00:00:00']]);
    }

    private function dispatchReviewerRemoval(): DispatchResult
    {
        $request = $this->xhrPostRequest(['status' => Episciences_Reviewer::STATUS_UNINVITED], true, ['aid' => '5']);

        return $this->dispatch(AdministratepaperController::class, 'savereviewerremoval', $request);
    }

    private function dispatchInvitationAcceptance(): DispatchResult
    {
        $request = $this->xhrPostRequest($this->formToken('accept_invitation_5'), false, ['aid' => '5', 'docid' => (string)self::DOCID]);

        return $this->dispatch(AdministratepaperController::class, 'saveacceptreviewerinvitation', $request);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function reviewerAssignmentEndpoints(): iterable
    {
        yield 'savereviewerremoval' => ['dispatchReviewerRemoval'];
        yield 'saveacceptreviewerinvitation' => ['dispatchInvitationAcceptance'];
    }

    /**
     * A refused reviewer change answers its error status with a JSON message, and writes nothing
     */
    private function assertReviewerChangeRefused(DispatchResult $result, int $status): void
    {
        self::assertSame($status, $result->statusCode());
        $json = $result->json();
        self::assertIsArray($json);
        self::assertSame(0, $json['status']);
        self::assertNotSame('', $json['message']);
        $this->assertNothingWritten();
    }

    #[DataProvider('reviewerAssignmentEndpoints')]
    public function testReviewerAssignmentOfAnotherJournal(string $dispatch): void
    {
        $this->logInAsSecretary();
        $this->givenReviewerAssignment(self::OTHER_RVID);
        $this->givenPaper(self::OTHER_RVID);

        $result = $this->{$dispatch}();

        $this->assertReviewerChangeRefused($result, 404);
        self::assertSame([[AccessLog::NOT_FOUND_MASKED, 'assignment_not_in_journal', 5]], $this->loggedEvents('reason', 'aid'));
    }

    #[DataProvider('reviewerAssignmentEndpoints')]
    public function testReviewerAssignmentOfAnUnassignedPaperForAGuestEditor(string $dispatch): void
    {
        $this->logInAs([Episciences_Acl::ROLE_GUEST_EDITOR]);
        $this->givenReviewerAssignment(RVID);
        $this->givenPaper();

        $result = $this->{$dispatch}();

        $this->assertReviewerChangeRefused($result, 403);
        self::assertContains([AccessLog::HTTP_FORBIDDEN, 'paper_permissions'], $this->loggedEvents());
    }

    #[DataProvider('reviewerAssignmentEndpoints')]
    public function testReviewerAssignmentOfAPaperWithAConflictOfInterest(string $dispatch): void
    {
        $this->logInAsSecretary();
        $this->givenReviewerAssignment(RVID);
        // No answer to the conflict of interest check yet: the paper may not be managed
        $this->givenPaper(RVID, [], [Episciences_Review::SETTING_SYSTEM_IS_COI_ENABLED => 1]);

        $result = $this->{$dispatch}();

        $this->assertReviewerChangeRefused($result, 403);
        self::assertContains([AccessLog::HTTP_FORBIDDEN, 'conflict_of_interest'], $this->loggedEvents());
    }

    #[DataProvider('reviewerAssignmentEndpoints')]
    public function testEditorAssignmentIsNotAReviewerAssignment(string $dispatch): void
    {
        $this->logInAsSecretary();
        $this->givenReviewerAssignment(RVID, 0, Episciences_Acl::ROLE_EDITOR);
        $this->givenPaper();

        $result = $this->{$dispatch}();

        $this->assertReviewerChangeRefused($result, 404);
        self::assertSame([[AccessLog::NOT_FOUND_MASKED, 'assignment_role_mismatch', 5]], $this->loggedEvents('reason', 'aid'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function reviewerAssignmentForms(): iterable
    {
        yield 'removereviewer' => ['removereviewer'];
        yield 'updatedeadline' => ['updatedeadline'];
    }

    #[DataProvider('reviewerAssignmentForms')]
    public function testReviewerFormOfAnEditorAssignment(string $action): void
    {
        $this->logInAsSecretary();
        $this->givenReviewerAssignment(RVID, 0, Episciences_Acl::ROLE_EDITOR);
        $this->givenPaper();

        $result = $this->dispatch(AdministratepaperController::class, $action, $this->xhrPostRequest([], false, ['aid' => '5']));

        $this->assertRefused($result, 404);
        self::assertSame([[AccessLog::NOT_FOUND_MASKED, 'assignment_role_mismatch', 5]], $this->loggedEvents('reason', 'aid'));
    }

    public function testReviewerAssignmentLoadsItsPaperOnce(): void
    {
        $this->logInAsSecretary();
        $this->givenReviewerAssignment(RVID, 1);
        $this->givenPaper();
        $this->db->respondTo('/FROM `USER_TMP`/', [['ID' => 77, 'EMAIL' => 'reviewer@example.org', 'FIRSTNAME' => 'Re', 'LASTNAME' => 'Viewer', 'LANG' => 'en']]);

        $this->dispatchReviewerRemoval();

        $paperLoads = array_filter(
            $this->db->selects(),
            static fn(string $sql): bool => preg_match('/FROM `PAPERS`.*\bDOCID = /s', $sql) === 1
        );
        self::assertCount(1, $paperLoads);
    }

    public function testReviewerRemovalWithAMalformedAssignmentId(): void
    {
        $this->logInAsSecretary();
        $this->givenReviewerAssignment(RVID);
        $this->givenPaper();

        $request = $this->xhrPostRequest(['status' => Episciences_Reviewer::STATUS_UNINVITED], true, ['aid' => '5abc']);
        $result = $this->dispatch(AdministratepaperController::class, 'savereviewerremoval', $request);

        $this->assertReviewerChangeRefused($result, 404);
        self::assertSame([], $this->db->selects(), 'nothing is read');
    }

    public function testReviewerAssignmentOfAPaperManagedByAnUnassignedEditor(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_EDITOR]);
        $this->givenReviewerAssignment(RVID);
        $this->givenPaper();

        $result = $this->dispatchReviewerRemoval();

        $this->assertReviewerChangeRefused($result, 403);
        self::assertSame([[AccessLog::HTTP_FORBIDDEN, 'reviewer_removal_scope', self::DOCID]], $this->loggedEvents('reason', 'docid'));
    }

    public function testReviewerRemovalBySecretary(): void
    {
        $this->logInAsSecretary();
        $this->givenReviewerAssignment(RVID, 1);
        $this->givenPaper();
        $this->db->respondTo('/FROM `USER_TMP`/', [['ID' => 77, 'EMAIL' => 'reviewer@example.org', 'FIRSTNAME' => 'Re', 'LASTNAME' => 'Viewer', 'LANG' => 'en']]);

        $result = $this->dispatchReviewerRemoval();

        self::assertSame(200, $result->statusCode());
        $json = $result->json();
        self::assertIsArray($json);
        self::assertSame(1, $json['status']);
        self::assertSame(5, $json['id']);
        $cancelled = array_values(array_filter(
            $this->db->inserts(),
            static fn(array $insert): bool => $insert['table'] === T_ASSIGNMENTS
        ));
        self::assertSame('cancelled', $cancelled[0]['values']['STATUS']);
        self::assertSame(self::DOCID, (int)$cancelled[0]['values']['ITEMID']);
        self::assertSame([], $this->loggedEvents());
    }

    /**
     * The reviewer of an expired invitation was invited again since (newer assignment of the same reviewer)
     */
    private function givenReviewerInvitedAgain(): void
    {
        $this->db->respondTo('/FROM `USER_ASSIGNMENT` AS `a`\s+INNER JOIN `USER_ASSIGNMENT` AS `later`/', [['1' => '1']]);
    }

    /**
     * The status of a reviewer is read from their latest assignment: removing them from an older invitation would
     * cancel the new invitation or the review
     */
    public function testReviewerRemovalOfAnInvitationOfAReviewerInvitedAgainIsRefused(): void
    {
        $this->logInAsSecretary();
        $this->givenReviewerAssignment(RVID);
        $this->givenPaper();
        $this->givenReviewerInvitedAgain();

        $request = $this->xhrPostRequest(['subject' => 'Removal', 'body' => 'Body'], true, ['aid' => '5']);
        $result = $this->dispatch(AdministratepaperController::class, 'savereviewerremoval', $request);

        $this->assertReviewerChangeRefused($result, 409);
    }

    public function testReviewerRemovalFormOfAnInvitationOfAReviewerInvitedAgainIsRefused(): void
    {
        $this->logInAsSecretary();
        $this->givenReviewerAssignment(RVID);
        $this->givenPaper();
        $this->givenReviewerInvitedAgain();

        $result = $this->dispatch(AdministratepaperController::class, 'removereviewer', $this->xhrPostRequest([], false, ['aid' => '5']));

        self::assertSame(200, $result->statusCode());
        self::assertStringContainsString('role="alert" data-modal-hide-submit', $result->body());
        self::assertStringContainsString('invité de nouveau', $result->body());
        $this->assertNothingWritten();
    }

    /**
     * A reviewer who no longer exists (temporary account or account): the removal form answers 404 instead of failing
     *
     * @return iterable<string, array{0: int}> (TMP_USER of the assignment)
     */
    public static function missingReviewers(): iterable
    {
        yield 'temporary reviewer' => [1];
        yield 'reviewer with an account' => [0];
    }

    #[DataProvider('missingReviewers')]
    public function testReviewerRemovalFormOfAReviewerWhoNoLongerExistsAnswersNotFound(int $tmpUser): void
    {
        $this->logInAsSecretary();
        $this->givenReviewerAssignment(RVID, $tmpUser);
        $this->givenPaper();

        $result = $this->dispatch(AdministratepaperController::class, 'removereviewer', $this->xhrPostRequest([], false, ['aid' => '5']));

        self::assertSame(404, $result->statusCode());
        self::assertStringContainsString('role="alert"', $result->body());
        self::assertStringContainsString('Impossible de trouver le relecteur', $result->body());
        self::assertNull($result->redirectUrl());
        $this->assertNothingWritten();
    }

    public function testCancelledInvitationAcceptedBySecretary(): void
    {
        $this->logInAsSecretary();
        $this->givenReviewerAssignment(RVID);
        $this->givenPaper();

        $result = $this->dispatchInvitationAcceptance();

        self::assertSame(200, $result->statusCode());
        self::assertSame(['status' => 0, 'message' => 'Cette invitation a déjà reçu une réponse ou a été annulée'], $result->json());
        $this->assertNothingWritten();
        self::assertSame([], $this->loggedEvents());
    }

    public function testAcceptanceForATemporaryReviewerWhoseNameIsNotPlainTextCreatesNoAccount(): void
    {
        $this->logInAsSecretary();
        // the first matching answer is used: before the cancelled invitation of the assignment
        $this->db->respondTo('/FROM `USER_INVITATION`/', [['ID' => 3, 'AID' => 5, 'STATUS' => 'pending', 'SENDER_UID' => 1, 'SENDING_DATE' => '2026-01-01 00:00:00', 'EXPIRATION_DATE' => '2099-02-01 00:00:00']]);
        $this->givenReviewerAssignment(RVID, 1);
        $this->db->respondTo('/FROM `USER_TMP`/', [['ID' => 77, 'EMAIL' => 'tmp-account@example.org', 'FIRSTNAME' => 'Tem', 'LASTNAME' => '<b>Porary</b>', 'LANG' => 'en']]);
        $this->givenPaper(RVID, ['STATUS' => Episciences_Paper::STATUS_SUBMITTED]);

        $result = $this->dispatchInvitationAcceptance();

        self::assertSame(0, $result->json()['status']);
        self::assertStringStartsWith('Le nom ou le prénom de ce relecteur contient des caractères non autorisés', $result->json()['message']);
        $this->assertNothingWritten();
    }

    public function testInvitationAcceptanceFormOfAnAssignmentOfAnotherJournal(): void
    {
        $this->logInAsSecretary();
        $this->givenReviewerAssignment(self::OTHER_RVID);
        $this->givenPaper(self::OTHER_RVID);

        $result = $this->dispatch(AdministratepaperController::class, 'acceptreviewerinvitation', $this->xhrPostRequest([], false, ['aid' => '5']));

        self::assertSame("Impossible de retrouver l'invitation", $result->view->errorMessage);
        self::assertFalse(isset($result->view->reviewerEmail), 'the reviewer is not shown');
        self::assertSame([[AccessLog::NOT_FOUND_MASKED, 'assignment_not_in_journal']], $this->loggedEvents());
    }

    public function testInvitationAcceptanceFormOfAnUnassignedPaperForAGuestEditor(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_GUEST_EDITOR]);
        $this->givenReviewerAssignment(RVID);
        $this->givenPaper();

        $result = $this->dispatch(AdministratepaperController::class, 'acceptreviewerinvitation', $this->xhrPostRequest([], false, ['aid' => '5']));

        self::assertSame("Vous n'avez pas les droits suffisants pour effectuer cette action", $result->view->errorMessage);
        self::assertFalse(isset($result->view->reviewerEmail), 'the reviewer is not shown');
    }
}
