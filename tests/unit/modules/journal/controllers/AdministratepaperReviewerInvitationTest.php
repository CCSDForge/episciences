<?php

declare(strict_types=1);

namespace unit\modules\journal\controllers;

use AdministratepaperController;
use Ccsd_Db_Adapter_Cas;
use Ccsd_User_Models_UserMapper;
use Ccsd_View_Helper_Message;
use Episciences\Reviewer\InvitationToken;
use Episciences\Security\AccessLog;
use Episciences_Acl;
use Episciences_Mail;
use Episciences_Paper;
use Episciences_PapersManager;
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

require_once dirname(__DIR__, 3) . '/library/Episciences/Security/SecurityLogCaptureTrait.php';

/**
 * Reviewer invitation sent from the paper management page (savereviewerinvitation): the posted reviewer,
 * and the permanent id of the paper given to the invitation mail.
 */
final class AdministratepaperReviewerInvitationTest extends ControllerTestCase
{
    use SecurityLogCaptureTrait;

    private const int DOCID = 12;
    /** A later version: its permanent id is not its docid */
    private const int PAPERID = 7;
    private const int REVIEWER_UID = 77;

    private const string ACCOUNT_EMAIL = 'account@example.org';

    private ?Zend_Db_Adapter_Abstract $previousCasAdapter = null;

    /** @var list<string> mails waiting to be sent before the test */
    private array $unsentMailsBefore = [];

    #[\Override]
    public static function setUpBeforeClass(): void
    {
        self::loadController('journal', 'AdministratepaperController');
        // The invitation form is rendered by a view script loading vendor libraries
        if (function_exists('defineVendorJsLibraries')) {
            defineVendorJsLibraries();
        }
    }

    #[\Override]
    protected function setUp(): void
    {
        Episciences_User_AssignmentsManager::setCachePool(new ArrayAdapter(0, false));
        self::mailPaperIds([]);
        $this->unsentMailsBefore = self::unsentMails();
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
        self::accountCache([self::REVIEWER_UID => [
            'UID' => self::REVIEWER_UID,
            'USERNAME' => 'reviewer',
            'EMAIL' => self::ACCOUNT_EMAIL,
            'CIV' => '',
            'FIRSTNAME' => 'Ada',
            'MIDDLENAME' => '',
            'LASTNAME' => 'Lovelace',
            'TIME_REGISTERED' => '2026-01-01 00:00:00',
            'TIME_MODIFIED' => '2026-01-01 00:00:00',
            'VALID' => 1,
        ]]);
        Zend_Controller_Action_HelperBroker::getStaticHelper('viewRenderer')->view?->clearVars();
        $router = Zend_Controller_Front::getInstance()->getRouter();
        if (!$router->hasRoute('default')) {
            $router->addDefaultRoutes();
        }
        self::takeFlashMessages('success');
        self::takeFlashMessages(Ccsd_View_Helper_Message::MSG_ERROR);

        $this->givenJournal(['invitation_deadline' => '1 month', 'rating_deadline' => '1 month']);
        // The permanent id of the paper is only known from the paper itself
        $this->db->respondTo('/SELECT `papers`.`PAPERID` FROM `PAPERS`/', []);
        $this->db->respondTo('/FROM `PAPERS`/', [[
            'DOCID' => self::DOCID,
            'PAPERID' => self::PAPERID,
            'RVID' => RVID,
            'VID' => 0,
            'SID' => 0,
            'UID' => 99,
            'STATUS' => Episciences_Paper::STATUS_BEING_REVIEWED,
            'VERSION' => 2,
            'IDENTIFIER' => '1234',
            'REPOID' => 1,
            'FLAG' => 'submitted',
            'WHEN' => '2026-01-01 00:00:00',
            'SUBMISSION_DATE' => '2026-01-01 00:00:00',
            'MODIFICATION_DATE' => '2026-01-01 00:00:00',
            // The invitation page is built from the metadata of the paper
            'RECORD' => '<record><metadata><oai_dc:dc xmlns:oai_dc="http://www.openarchives.org/OAI/2.0/oai_dc/" xmlns:dc="http://purl.org/dc/elements/1.1/">'
                . '<dc:title>Paper title</dc:title></oai_dc:dc></metadata></record>',
        ]]);
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
    }

    #[\Override]
    protected function tearDown(): void
    {
        Episciences_User_AssignmentsManager::setCachePool(new ArrayAdapter(0, false));
        self::accountCache([]);
        self::mailPaperIds([]);
        (new ReflectionProperty(Ccsd_Db_Adapter_Cas::class, 'cas_adapter'))->setValue(null, $this->previousCasAdapter);
        self::takeFlashMessages('success');
        self::takeFlashMessages(Ccsd_View_Helper_Message::MSG_ERROR);
        $this->removeInvitationMails();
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
    private function removeInvitationMails(): void
    {
        $spool = EPISCIENCES_MAIL_PATH . 'unsent/';
        foreach (array_diff(self::unsentMails(), $this->unsentMailsBefore) as $folder) {
            $mailFile = $spool . $folder . '/mail.xml';
            if (!is_file($mailFile) || !str_contains((string)file_get_contents($mailFile), self::ACCOUNT_EMAIL)) {
                continue;
            }
            foreach (array_diff(scandir($spool . $folder) ?: [], ['.', '..']) as $file) {
                unlink($spool . $folder . '/' . $file);
            }
            rmdir($spool . $folder);
        }
    }

    /**
     * @param array<int, array<string, mixed>> $accounts accounts of the CAS database, by UID
     */
    private static function accountCache(array $accounts): void
    {
        (new ReflectionProperty(Ccsd_User_Models_UserMapper::class, '_cache'))->setValue(null, $accounts);
    }

    /**
     * @param array<int, int|null> $paperIds permanent ids already resolved by the mails, by docid
     */
    private static function mailPaperIds(array $paperIds): void
    {
        (new ReflectionProperty(Episciences_Mail::class, '_cache'))->setValue(null, $paperIds);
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

    private function invite(string $reviewer, string $body = 'Would you review paper %%PERMANENT_ARTICLE_ID%%?'): DispatchResult
    {

        $request = $this->postRequest([
            'csrf_token' => $this->requestToken(),
            'referer' => '/administratepaper/view?id=' . self::DOCID,
            'reviewer' => $reviewer,
            'deadline' => '2026-03-01',
            'subject' => 'Invitation for paper %%PERMANENT_ARTICLE_ID%%',
            'body' => $body,
        ], false, ['docid' => (string)self::DOCID]);

        return $this->dispatch(AdministratepaperController::class, 'savereviewerinvitation', $request);
    }

    /**
     * HTML bodies of the mails written to the spool by the test, decoded as Episciences_Mail_Sender::send() does
     *
     * @return list<string>
     */
    private function sentMailBodies(): array
    {
        $bodies = [];
        foreach (array_diff(self::unsentMails(), $this->unsentMailsBefore) as $folder) {
            $xml = simplexml_load_file(EPISCIENCES_MAIL_PATH . 'unsent/' . $folder . '/mail.xml');
            self::assertNotFalse($xml);
            $bodies[] = htmlspecialchars_decode((string)$xml->bodyHtml);
        }

        return $bodies;
    }

    /**
     * Mails logged on the paper
     *
     * @return list<array<string, mixed>>
     */
    private function loggedMails(): array
    {
        $mails = [];
        foreach ($this->db->inserts() as $insert) {
            $detail = json_decode((string)($insert['values']['DETAIL'] ?? ''), true);
            if (is_array($detail) && isset($detail['mail']) && is_array($detail['mail'])) {
                $mails[] = $detail['mail'];
            }
        }

        return $mails;
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function reviewersThatAreNotJsonObjects(): iterable
    {
        yield 'text' => ['not a reviewer'];
        yield 'JSON text' => ['"Ada Lovelace"'];
        yield 'JSON number' => ['77'];
    }

    #[DataProvider('reviewersThatAreNotJsonObjects')]
    public function testReviewerThatIsNotAJsonObjectIsRefused(string $reviewer): void
    {
        $result = $this->invite($reviewer);

        self::assertSame('/administratepaper/view?id=' . self::DOCID, $result->redirectUrl());
        self::assertNotSame([], self::takeFlashMessages(Ccsd_View_Helper_Message::MSG_ERROR));
        self::assertSame([], $this->db->inserts());
        self::assertSame([], $this->db->updates());
    }

    /**
     * @return iterable<string, array{string, mixed}>
     */
    public static function refusedNamesOfNewReviewers(): iterable
    {
        yield 'first name' => ['firstname', '<b>Ada</b>'];
        yield 'last name' => ['lastname', '<b>Lovelace</b>'];
        yield 'full name, used by the mail' => ['full_name', 'Ada &lt;Lovelace'];
        yield 'not a text' => ['lastname', ['Lovelace']];
    }

    #[DataProvider('refusedNamesOfNewReviewers')]
    public function testNewReviewerWhoseNameIsNotPlainTextIsRefused(string $field, mixed $value): void
    {
        $reviewer = [$field => $value] + ['id' => null, 'invitation_type' => 3, 'email' => 'ada@example.org', 'firstname' => '', 'lastname' => 'Lovelace', 'full_name' => 'Lovelace', 'locale' => 'en'];

        $result = $this->invite(json_encode($reviewer, JSON_THROW_ON_ERROR));

        self::assertSame('/administratepaper/view?id=' . self::DOCID, $result->redirectUrl());
        self::assertSame(
            ['Un nom ou un prénom ne peut contenir ni les signes < et >, ni code HTML, ni caractère de contrôle.'],
            self::takeFlashMessages(Ccsd_View_Helper_Message::MSG_ERROR)
        );
        self::assertSame([], $this->db->inserts());
    }

    /**
     * Invitation posted with a token that is not the one of the session (session renewed meanwhile)
     *
     * @param array<string, string> $fields posted fields replacing the default ones
     * @param array<string, string> $query parameters of the address of the form
     * @param array<string, string> $headers headers of the browser (sent by the invitation page of this site by default)
     */
    private function inviteWithExpiredForm(string $reviewer, bool $xhr = false, array $fields = [], array $query = [], array $headers = ['Sec-Fetch-Site' => 'same-origin']): DispatchResult
    {
        // The session has a token, the form sends another one (sent from an older session)
        $this->requestToken();
        $request = $this->postRequest(array_merge([
            'csrf_token' => 'expired-token',
            'referer' => '/administratepaper/view?id=' . self::DOCID,
            'reviewer' => $reviewer,
            'cc' => 'copy@example.org',
            'bcc' => 'hidden@example.org',
            'deadline' => '2026-03-01',
            'subject' => 'Invitation </script> for paper',
            'body' => '<p>Dear Ada, would you review this paper? %%INVITATION_URL%%</p>',
        ], $fields), false, ['docid' => (string)self::DOCID]);
        $request->setQuery($query);
        $request->setHeaders($headers);
        if ($xhr) {
            $request->setHeader('X-Requested-With', 'XMLHttpRequest');
        }

        $result = $this->dispatch(AdministratepaperController::class, 'savereviewerinvitation', $request);
        self::assertContains([AccessLog::CSRF_FAILED, AccessLog::REASON_CSRF_MISMATCH], $this->loggedEvents());

        return $result;
    }

    public function testExpiredFormDisplaysTheInvitationAgainWithWhatTheEditorWrote(): void
    {
        $reviewer = ['id' => self::REVIEWER_UID, 'invitation_type' => 1, 'email' => self::ACCOUNT_EMAIL, 'full_name' => 'Ada Lovelace', 'locale' => 'en', 'injected' => ['not kept']];

        $result = $this->inviteWithExpiredForm(json_encode($reviewer, JSON_THROW_ON_ERROR));

        self::assertNull($result->redirectUrl());
        self::assertSame([], $this->db->inserts(), 'the invitation is not sent');
        self::assertSame([], $this->loggedMails());

        $view = $result->view;
        self::assertNotNull($view);
        $draft = json_decode((string)$view->js_draft, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('Invitation </script> for paper', $draft['subject']);
        self::assertSame('<p>Dear Ada, would you review this paper? %%INVITATION_URL%%</p>', $draft['body']);
        self::assertSame(
            ['id' => self::REVIEWER_UID, 'invitation_type' => 1, 'email' => self::ACCOUNT_EMAIL, 'full_name' => 'Ada Lovelace', 'locale' => 'en', 'user_name' => 'reviewer', 'screen_name' => 'Ada Lovelace'],
            $draft['reviewer'],
            'the posted fields of the reviewer are not kept, the account is read again'
        );
        self::assertStringNotContainsString('</script>', (string)$view->js_draft, 'the draft is written in a script of the page');

        $form = $view->invitation_form;
        self::assertInstanceOf(\Zend_Form::class, $form);
        self::assertSame('copy@example.org', $form->getValue('cc'));
        self::assertSame('hidden@example.org', $form->getValue('bcc'));
        self::assertSame('2026-03-01', $form->getValue('deadline'));

        self::assertSame(
            ["Votre session a expiré ou la page est restée ouverte trop longtemps : par sécurité, l'invitation n'a pas été envoyée. Votre message a été conservé : merci de le vérifier, de joindre à nouveau vos fichiers, le cas échéant, puis de l'envoyer à nouveau."],
            self::takeFlashMessages(Ccsd_View_Helper_Message::MSG_ERROR)
        );
    }

    public function testExpiredFormGivesBackTheAccountAsItIsNow(): void
    {
        // Address changed since the page was opened, invitation type written with a leading zero
        $reviewer = ['id' => (string)self::REVIEWER_UID, 'invitation_type' => '01', 'email' => 'former@example.org', 'full_name' => 'Former name', 'locale' => 'en'];

        $result = $this->inviteWithExpiredForm(json_encode($reviewer, JSON_THROW_ON_ERROR));

        $draft = json_decode((string)$result->view?->js_draft, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(self::REVIEWER_UID, $draft['reviewer']['id']);
        self::assertSame(1, $draft['reviewer']['invitation_type']);
        self::assertSame(self::ACCOUNT_EMAIL, $draft['reviewer']['email']);
        self::assertSame('Ada Lovelace', $draft['reviewer']['full_name']);
    }

    public function testExpiredFormGivesBackTheNamesAndLanguageOfTheAccountNotThePostedOnes(): void
    {
        $reviewer = ['id' => self::REVIEWER_UID, 'invitation_type' => 1, 'email' => self::ACCOUNT_EMAIL, 'full_name' => 'Ada Lovelace', 'locale' => 'xx', 'user_name' => 'forged', 'screen_name' => 'Forged'];

        $result = $this->inviteWithExpiredForm(json_encode($reviewer, JSON_THROW_ON_ERROR));

        $draft = json_decode((string)$result->view?->js_draft, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('en', $draft['reviewer']['locale']);
        self::assertSame('reviewer', $draft['reviewer']['user_name']);
        self::assertSame('Ada Lovelace', $draft['reviewer']['screen_name']);
    }

    public function testExpiredFormOfANewTemporaryAccountKeepsOnlyThePostedFields(): void
    {
        $reviewer = ['id' => null, 'invitation_type' => 3, 'email' => 'ada@example.org', 'full_name' => 'Ada Lovelace'];

        $result = $this->inviteWithExpiredForm(json_encode($reviewer, JSON_THROW_ON_ERROR));

        $draft = json_decode((string)$result->view?->js_draft, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(['id', 'invitation_type', 'email', 'full_name'], array_keys($draft['reviewer']), 'a field not posted is not added');
    }

    /**
     * @return array<string, array{array<string, string>, string|null, bool}>
     */
    public static function requestOrigins(): array
    {
        return [
            'same origin' => [['Sec-Fetch-Site' => 'same-origin'], null, true],
            'another subdomain of the site' => [['Sec-Fetch-Site' => 'same-site', 'Origin' => 'https://other.example.org'], 'journal.example.org', false],
            'another site' => [['Sec-Fetch-Site' => 'cross-site'], null, false],
            'origin of this host only' => [['Origin' => 'https://journal.example.org'], 'journal.example.org', true],
            'origin of this host and port' => [['Origin' => 'http://journal.example.org:8080'], 'journal.example.org:8080', true],
            'origin of another host' => [['Origin' => 'https://other.example.org'], 'journal.example.org', false],
            'opaque origin' => [['Origin' => 'null'], 'journal.example.org', false],
            'no header' => [[], 'journal.example.org', false],
        ];
    }

    /**
     * @param array<string, string> $headers
     */
    #[DataProvider('requestOrigins')]
    public function testExpiredFormIsGivenBackOnlyToTheInvitationPageOfThisSite(array $headers, ?string $host, bool $kept): void
    {
        $previousHost = $_SERVER['HTTP_HOST'] ?? null;
        $_SERVER['HTTP_HOST'] = $host;
        $reviewer = ['id' => self::REVIEWER_UID, 'invitation_type' => 1, 'email' => self::ACCOUNT_EMAIL, 'full_name' => 'Ada Lovelace'];

        try {
            $result = $this->inviteWithExpiredForm(json_encode($reviewer, JSON_THROW_ON_ERROR), false, ['reinvite_uid' => '404'], [], $headers);
        } finally {
            $_SERVER['HTTP_HOST'] = $previousHost;
        }

        self::assertSame([], $this->db->inserts(), 'the invitation is not sent');
        $view = $result->view;
        self::assertNotNull($view);
        self::assertNull($view->js_uid, 'the reviewer invited again is given back by the draft only');
        $form = $view->invitation_form;
        self::assertInstanceOf(\Zend_Form::class, $form);
        $messages = self::takeFlashMessages(Ccsd_View_Helper_Message::MSG_ERROR);
        if ($kept) {
            self::assertIsString($view->js_draft);
            self::assertSame('copy@example.org', $form->getValue('cc'));
            self::assertStringContainsString('Votre message a été conservé', $messages[0]);
            return;
        }
        self::assertNull($view->js_draft);
        self::assertNotSame('copy@example.org', $form->getValue('cc'), 'nothing posted is written in the page');
        self::assertSame(
            ["Votre session a expiré ou la page est restée ouverte trop longtemps : par sécurité, l'invitation n'a pas été envoyée. Merci de recommencer."],
            $messages
        );
    }

    public function testExpiredFormOfAnUnknownAccountStartsAgainFromTheReviewerChoice(): void
    {
        $reviewer = ['id' => 404, 'invitation_type' => 2, 'email' => 'nobody@example.org', 'full_name' => 'Nobody', 'locale' => 'en'];

        $result = $this->inviteWithExpiredForm(json_encode($reviewer, JSON_THROW_ON_ERROR));

        self::assertNull($result->view?->js_draft);
    }

    /**
     * @return array<string, array{array<string, mixed>, bool}>
     */
    public static function newTemporaryAccounts(): array
    {
        return [
            'with an address' => [['id' => null, 'invitation_type' => 3, 'email' => 'ada@example.org', 'full_name' => 'Ada Lovelace', 'locale' => 'en'], true],
            'without an address' => [['id' => null, 'invitation_type' => 3, 'full_name' => 'Ada Lovelace', 'locale' => 'en'], false],
            'without an id nor a temporary account' => [['id' => null, 'invitation_type' => 1, 'email' => 'ada@example.org', 'locale' => 'en'], false],
            'with an id that is not one' => [['id' => 'x', 'invitation_type' => 1, 'email' => 'ada@example.org', 'locale' => 'en'], false],
        ];
    }

    /**
     * @param array<string, mixed> $reviewer
     */
    #[DataProvider('newTemporaryAccounts')]
    public function testExpiredFormGivesBackAReviewerTheInvitationCouldBeSentTo(array $reviewer, bool $kept): void
    {
        $result = $this->inviteWithExpiredForm(json_encode($reviewer, JSON_THROW_ON_ERROR));

        if (!$kept) {
            self::assertNull($result->view?->js_draft);
            return;
        }
        $draft = json_decode((string)$result->view?->js_draft, true, 512, JSON_THROW_ON_ERROR);
        self::assertNull($draft['reviewer']['id']);
        self::assertSame(3, $draft['reviewer']['invitation_type']);
        self::assertSame('ada@example.org', $draft['reviewer']['email']);
    }

    public function testExpiredFormWithAMessageThatIsNotUtf8IsDisplayedAgain(): void
    {
        $reviewer = ['id' => self::REVIEWER_UID, 'invitation_type' => 1, 'email' => self::ACCOUNT_EMAIL, 'full_name' => 'Ada Lovelace', 'locale' => 'en'];

        $result = $this->inviteWithExpiredForm(json_encode($reviewer, JSON_THROW_ON_ERROR), false, ['subject' => "Invitation \xC3"]);

        $draft = json_decode((string)$result->view?->js_draft, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame("Invitation \u{FFFD}", $draft['subject']);
    }

    public function testExpiredFormReadsThePaperAndTheVolumeAlreadyChecked(): void
    {
        $reviewer = ['id' => self::REVIEWER_UID, 'invitation_type' => 1, 'email' => self::ACCOUNT_EMAIL, 'full_name' => 'Ada Lovelace', 'locale' => 'en'];

        $result = $this->inviteWithExpiredForm(
            json_encode($reviewer, JSON_THROW_ON_ERROR),
            false,
            ['docid' => '999'],
            ['page' => '/administratepaper/list?title="a<b>"&docid=999', 'special_issue' => 'a "b"']
        );

        $form = $result->view?->invitation_form;
        self::assertInstanceOf(\Zend_Form::class, $form);
        $action = (string)$form->getAction();
        self::assertStringNotContainsString('"', $action);
        self::assertStringNotContainsString('<', $action);
        parse_str((string)parse_url($action, PHP_URL_QUERY), $query);
        // The paper checked, no volume: the special issue sent in the address is not written in the page
        self::assertSame(['docid' => (string)self::DOCID, 'page' => '/administratepaper/list?title="a<b>"&docid=999'], $query);
        self::assertSame(self::DOCID, (int)$result->view?->paper?->getDocid());

        $html = $form->render($result->view);
        // The form written by the view script of the mail forms
        self::assertSame(1, preg_match('/<form data-library="ccsd"[^>]* action="([^"]*)"/', $html, $matches));
        self::assertSame(htmlspecialchars($action, ENT_QUOTES), $matches[1]);
    }

    public function testExpiredFormWithoutAValidReviewerStartsAgainFromTheReviewerChoice(): void
    {
        $result = $this->inviteWithExpiredForm('not a reviewer');

        self::assertNull($result->redirectUrl());
        self::assertNull($result->view?->js_draft);
        self::assertSame([], $this->db->inserts());
        self::assertCount(1, self::takeFlashMessages(Ccsd_View_Helper_Message::MSG_ERROR));
    }

    public function testExpiredFormSentByAScriptIsAnsweredForbidden(): void
    {
        $result = $this->inviteWithExpiredForm('not a reviewer', true);

        self::assertSame(403, $result->statusCode());
        self::assertNull($result->redirectUrl());
        self::assertSame([], self::takeFlashMessages(Ccsd_View_Helper_Message::MSG_ERROR));
    }

    public function testInvitationOpenedBeforeAnotherOneIsStillSent(): void
    {
        $firstTab = Episciences_PapersManager::getReviewerInvitationForm(self::DOCID, null, '/administratepaper/view?id=' . self::DOCID, []);
        // Another invitation opened afterwards, in another tab
        Episciences_PapersManager::getReviewerInvitationForm(self::DOCID, null, '/administratepaper/view?id=' . self::DOCID, []);

        $request = $this->postRequest([
            'csrf_token' => (string)$firstTab->getElement('csrf_token')?->getValue(),
            'referer' => '/administratepaper/view?id=' . self::DOCID,
            'reviewer' => json_encode(['id' => self::REVIEWER_UID, 'invitation_type' => 1, 'email' => self::ACCOUNT_EMAIL, 'full_name' => 'Ada Lovelace', 'locale' => 'en'], JSON_THROW_ON_ERROR),
            'deadline' => '2026-03-01',
            'subject' => 'Invitation',
            'body' => 'Would you review this paper?',
        ], false, ['docid' => (string)self::DOCID]);
        $this->dispatch(AdministratepaperController::class, 'savereviewerinvitation', $request);

        self::assertSame(['Votre invitation a bien été envoyée.'], self::takeFlashMessages('success'));
        self::assertSame([], self::takeFlashMessages(Ccsd_View_Helper_Message::MSG_ERROR));
    }

    public function testInvitationMailGivesThePermanentIdOfThePaper(): void
    {
        $result = $this->invite(json_encode(['id' => self::REVIEWER_UID, 'invitation_type' => 1, 'email' => self::ACCOUNT_EMAIL, 'full_name' => 'Ada Lovelace', 'locale' => 'en'], JSON_THROW_ON_ERROR));

        self::assertSame(['Votre invitation a bien été envoyée.'], self::takeFlashMessages('success'), (string)$result->redirectUrl());
        $mails = $this->loggedMails();
        self::assertCount(1, $mails);
        self::assertStringContainsString('review paper ' . self::PAPERID . '?', (string)($mails[0]['bodyText'] ?? ''));
    }

    /**
     * The invitation link holds the token that gives access to the invitation: it must never lead to another site
     */
    public function testInvitationMailLinksToTheJournalWhateverTheHostOfTheRequest(): void
    {
        if (!(new InvitationToken())->isConfigured()) {
            self::markTestSkipped('REVIEWER_INVITATION_HMAC_SECRET not configured.');
        }

        $previousHost = $_SERVER['HTTP_HOST'] ?? null;
        $_SERVER['HTTP_HOST'] = 'forged-host.example.org';
        try {
            $this->invite(
                json_encode(['id' => self::REVIEWER_UID, 'invitation_type' => 1, 'email' => self::ACCOUNT_EMAIL, 'full_name' => 'Ada Lovelace', 'locale' => 'en'], JSON_THROW_ON_ERROR),
                '<p>%%INVITATION_URL%%</p><p>%%PAPER_URL%%</p><p>%%RECIPIENT_USERNAME_LOST_LOGIN%%</p><p>%%RECIPIENT_FORGOTTEN_USERNAME_LINK%%</p>'
            );
        } finally {
            if ($previousHost === null) {
                unset($_SERVER['HTTP_HOST']);
            } else {
                $_SERVER['HTTP_HOST'] = $previousHost;
            }
        }

        $sentBodies = $this->sentMailBodies();
        self::assertCount(1, $sentBodies);
        $site = preg_quote(rtrim(APPLICATION_URL, '/'), '~');
        self::assertMatchesRegularExpression(
            "~^<p>$site/reviewer/invitation/id/\\d+(?:/lang/en)?/token/[0-9a-f]{64}</p>"
            . "<p>$site/paper/view/id/" . self::DOCID . '</p>'
            . "<p>$site/user/lostlogin</p><p>$site/user/lostlogin</p>$~",
            $sentBodies[0]
        );
    }

    /**
     * The history of the paper is read by its editors: the link that opens the invitation is only in the mail sent
     */
    public function testInvitationLinkIsNotInTheHistoryOfThePaper(): void
    {
        $this->invite(
            json_encode(['id' => self::REVIEWER_UID, 'invitation_type' => 1, 'email' => self::ACCOUNT_EMAIL, 'full_name' => 'Ada Lovelace', 'locale' => 'en'], JSON_THROW_ON_ERROR),
            '<p>Your invitation: %%INVITATION_URL%%</p><p>%%PAPER_URL%%</p>'
        );

        $sentBodies = $this->sentMailBodies();
        self::assertCount(1, $sentBodies);
        self::assertStringContainsString('/reviewer/invitation/id/', $sentBodies[0]);

        $mails = $this->loggedMails();
        self::assertCount(1, $mails);
        foreach (['bodyHtml', 'bodyText'] as $part) {
            // the text version is wrapped
            $body = str_replace("\n", ' ', (string)($mails[0][$part] ?? ''));
            self::assertStringContainsString('Your invitation: [not stored in the log]', $body);
            self::assertStringContainsString('/paper/view/id/' . self::DOCID, $body);
        }
        self::assertStringNotContainsString('reviewer/invitation', (string)json_encode($mails, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }
}
