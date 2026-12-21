<?php

declare(strict_types=1);

namespace unit\modules\journal\controllers;

use AdministratepaperController;
use Ccsd_Db_Adapter_Cas;
use Ccsd_User_Models_UserMapper;
use Ccsd_View_Helper_Message;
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

    private function invite(string $reviewer): DispatchResult
    {

        $request = $this->postRequest([
            'csrf_token' => $this->requestToken(),
            'referer' => '/administratepaper/view?id=' . self::DOCID,
            'reviewer' => $reviewer,
            'deadline' => '2026-03-01',
            'subject' => 'Invitation for paper %%PERMANENT_ARTICLE_ID%%',
            'body' => 'Would you review paper %%PERMANENT_ARTICLE_ID%%?',
        ], false, ['docid' => (string)self::DOCID]);

        return $this->dispatch(AdministratepaperController::class, 'savereviewerinvitation', $request);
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
     * Invitation posted with a token that is not the one of the session (session renewed meanwhile)
     */
    private function inviteWithExpiredForm(string $reviewer, bool $xhr = false): DispatchResult
    {
        // The session has a token, the form sends another one (sent from an older session)
        $this->requestToken();
        $request = $this->postRequest([
            'csrf_token' => 'expired-token',
            'referer' => '/administratepaper/view?id=' . self::DOCID,
            'reviewer' => $reviewer,
            'cc' => 'copy@example.org',
            'bcc' => 'hidden@example.org',
            'deadline' => '2026-03-01',
            'subject' => 'Invitation </script> for paper',
            'body' => '<p>Dear Ada, would you review this paper? %%INVITATION_URL%%</p>',
        ], false, ['docid' => (string)self::DOCID]);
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
            ['id' => self::REVIEWER_UID, 'invitation_type' => 1, 'email' => self::ACCOUNT_EMAIL, 'full_name' => 'Ada Lovelace', 'locale' => 'en'],
            array_filter($draft['reviewer'], static fn(mixed $value): bool => $value !== null)
        );
        self::assertStringNotContainsString('</script>', (string)$view->js_draft, 'the draft is written in a script of the page');

        $form = $view->invitation_form;
        self::assertInstanceOf(\Zend_Form::class, $form);
        self::assertSame('copy@example.org', $form->getValue('cc'));
        self::assertSame('hidden@example.org', $form->getValue('bcc'));
        self::assertSame('2026-03-01', $form->getValue('deadline'));

        self::assertSame(
            ["Votre session a expiré ou la page est restée ouverte trop longtemps : par sécurité, l'invitation n'a pas été envoyée. Votre message a été conservé : merci de le vérifier puis de l'envoyer à nouveau."],
            self::takeFlashMessages(Ccsd_View_Helper_Message::MSG_ERROR)
        );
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
}
