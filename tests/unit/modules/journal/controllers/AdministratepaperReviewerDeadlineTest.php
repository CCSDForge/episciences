<?php

declare(strict_types=1);

namespace unit\modules\journal\controllers;

use AdministratepaperController;
use Ccsd_Db_Adapter_Cas;
use Ccsd_User_Models_UserMapper;
use Episciences\Security\AccessLog;
use Episciences_Acl;
use Episciences_Paper;
use Episciences_Paper_Logger;
use Episciences_User_Assignment;
use Episciences_User_AssignmentsManager;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionProperty;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use unit\library\Episciences\Security\SecurityLogCaptureTrait;
use unit\modules\ControllerTestCase;
use unit\modules\support\DispatchResult;
use unit\modules\support\RecordingDbAdapter;
use Zend_Db_Adapter_Abstract;
use Zend_Controller_Action_HelperBroker;
use Zend_Controller_Front;
use Zend_Form;
use Zend_Locale;
use Zend_Registry;

require_once dirname(__DIR__, 3) . '/library/Episciences/Security/SecurityLogCaptureTrait.php';

/**
 * New rating deadline of a reviewer (updatedeadline, savenewdeadline): the dates allowed by the journal
 * are counted from the current deadline of the reviewer, not from today.
 */
final class AdministratepaperReviewerDeadlineTest extends ControllerTestCase
{
    use SecurityLogCaptureTrait;

    private const int DOCID = 12;
    private const int AID = 5;
    /** Far from today: a range counted from today would not contain it */
    private const string CURRENT_DEADLINE = '2020-01-01';

    private mixed $previousLocale = null;

    /** @var array<string, mixed>|null row of the assignment, null when there is none */
    private ?array $assignment = null;

    private int $paperStatus = Episciences_Paper::STATUS_BEING_REVIEWED;

    /** Uid of the editor assigned to the paper, null when the paper has no editor */
    private ?int $editorUid = null;

    private ?Zend_Db_Adapter_Abstract $previousCasAdapter = null;

    /** @var array<string, string> */
    private array $journalSettings = ['rating_deadline_min' => '1 day', 'rating_deadline_max' => '1 month'];

    #[\Override]
    public static function setUpBeforeClass(): void
    {
        self::loadController('journal', 'AdministratepaperController');
    }

    #[\Override]
    protected function setUp(): void
    {
        $registry = Zend_Registry::getInstance();
        $this->previousLocale = $registry->isRegistered('Zend_Locale') ? $registry->get('Zend_Locale') : null;
        $registry->set('Zend_Locale', new Zend_Locale('en_US'));
        Episciences_User_AssignmentsManager::setCachePool(new ArrayAdapter(0, false));
        Zend_Controller_Action_HelperBroker::getStaticHelper('viewRenderer')->view?->clearVars();
        $router = Zend_Controller_Front::getInstance()->getRouter();
        if (!$router->hasRoute('default')) {
            $router->addDefaultRoutes();
        }

        // Settings read when the action runs: a test may change them first
        $this->db->respondTo('/FROM `REVIEW_SETTING` WHERE \\(RVID = ' . RVID . '\\)/', fn(): array => array_map(
            static fn(string $setting, string $value): array => ['RVID' => RVID, 'SETTING' => $setting, 'VALUE' => $value],
            array_keys($this->journalSettings),
            array_values($this->journalSettings)
        ));
        $this->givenJournal();
        // The journal is also looked up by its code
        $this->db->respondTo('/FROM `REVIEW` WHERE \(CODE = /', [['RVID' => RVID, 'CODE' => 'unittests', 'NAME' => 'Unit tests', 'STATUS' => 1]]);
        $this->assignment = [
            'ID' => self::AID,
            'RVID' => RVID,
            'ITEMID' => self::DOCID,
            'ITEM' => Episciences_User_Assignment::ITEM_PAPER,
            'UID' => 77,
            'TMP_USER' => 1,
            'ROLEID' => Episciences_User_Assignment::ROLE_REVIEWER,
            'STATUS' => Episciences_User_Assignment::STATUS_ACTIVE,
            'WHEN' => '2019-12-01 00:00:00',
            'DEADLINE' => self::CURRENT_DEADLINE . ' 00:00:00',
            'INVITATION_ID' => 3,
        ];
        $this->db->respondTo('/FROM `' . preg_quote(T_ASSIGNMENTS, '/') . '`/', fn(string $sql): array => $this->assignmentRows($sql));
        $this->db->respondTo('/FROM `USER_TMP`/', [['ID' => 77, 'EMAIL' => 'reviewer@example.org', 'FIRSTNAME' => 'Ada', 'LASTNAME' => 'Lovelace', 'LANG' => 'en']]);
        $this->db->respondTo('/FROM `PAPERS`/', fn(): array => [[
            'DOCID' => self::DOCID,
            'PAPERID' => self::DOCID,
            'RVID' => RVID,
            'VID' => 0,
            'SID' => 0,
            'UID' => 99,
            'STATUS' => $this->paperStatus,
            'VERSION' => 1,
            'IDENTIFIER' => '0123.45678',
            'REPOID' => 2,
            'FLAG' => 'submitted',
            'WHEN' => '2019-11-01 00:00:00',
            'SUBMISSION_DATE' => '2019-11-01 00:00:00',
            'MODIFICATION_DATE' => '2019-11-01 00:00:00',
            'RECORD' => '<record><metadata><oai_dc:dc xmlns:oai_dc="http://www.openarchives.org/OAI/2.0/oai_dc/" xmlns:dc="http://purl.org/dc/elements/1.1/">'
                . '<dc:title>Paper title</dc:title><dc:creator>Lovelace, Ada</dc:creator></oai_dc:dc></metadata></record>',
        ]]);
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
        self::accountCache([77 => [
            'UID' => 77,
            'USERNAME' => 'alovelace',
            'EMAIL' => 'account@example.org',
            'CIV' => '',
            'FIRSTNAME' => 'Ada',
            'MIDDLENAME' => '',
            'LASTNAME' => 'Lovelace',
            'TIME_REGISTERED' => '2019-01-01 00:00:00',
            'TIME_MODIFIED' => '2019-01-01 00:00:00',
            'VALID' => 1,
        ]]);
        $this->db->respondTo('/FROM `' . preg_quote(T_USERS, '/') . '`/', [['UID' => 77, 'uuid' => '00000000-0000-4000-8000-000000000077', 'LANGUEID' => 'en', 'SCREEN_NAME' => 'Ada Lovelace']]);
    }

    #[\Override]
    protected function tearDown(): void
    {
        Episciences_User_AssignmentsManager::setCachePool(new ArrayAdapter(0, false));
        self::accountCache([]);
        (new ReflectionProperty(Ccsd_Db_Adapter_Cas::class, 'cas_adapter'))->setValue(null, $this->previousCasAdapter);
        if ($this->previousLocale !== null) {
            Zend_Registry::set('Zend_Locale', $this->previousLocale);
        } else {
            Zend_Registry::getInstance()->offsetUnset('Zend_Locale');
        }
    }

    public function testDeadlineFormOffersTheDatesAroundTheCurrentDeadline(): void
    {
        // No mail template is loaded by the tests: the message of the form is left empty
        set_error_handler(static fn(): bool => true, E_DEPRECATED);
        try {
            $result = $this->dispatch(AdministratepaperController::class, 'updatedeadline', $this->xhrPostRequest([], false, ['aid' => (string)self::AID]));
        } finally {
            restore_error_handler();
        }

        $form = $result->view?->form;
        self::assertInstanceOf(Zend_Form::class, $form);
        $deadline = $form->getElement('deadline');
        self::assertNotNull($deadline);
        self::assertSame('2019-12-31', $deadline->getAttrib('attr-mindate'));
        self::assertSame('2020-02-01', $deadline->getAttrib('attr-maxdate'));
    }

    public function testNewDeadlineAfterTheAllowedRangeIsRefused(): void
    {
        $result = $this->dispatch(AdministratepaperController::class, 'savenewdeadline', $this->postRequest([
            'deadline' => '2020-03-01',
            'subject' => 'Deadline updated',
            'body' => 'New deadline',
        ], true, ['aid' => (string)self::AID]));

        $json = $result->json();
        self::assertIsArray($json);
        self::assertSame(0, $json['status']);
        self::assertIsString($json['message']);
        self::assertStringContainsString('antérieure', $json['message']);
        self::assertStringContainsString('2020', $json['message'], 'the last allowed date follows the current deadline');
        self::assertSame([], $this->db->updates());
        self::assertSame([], $this->db->inserts());
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function unusableAssignmentIds(): iterable
    {
        yield 'text' => ['abc'];
        yield 'zero' => ['0'];
        yield 'negative' => ['-5'];
        yield 'list' => [[(string)self::AID]];
    }

    #[DataProvider('unusableAssignmentIds')]
    public function testDeadlineOfAnUnusableAssignmentIdIsAnsweredAsUnknown(mixed $aid): void
    {
        $result = $this->dispatchNewDeadline(self::validDeadlinePost(), $aid);

        $this->assertAnsweredAsUnknown($result);
        self::assertSame([[AccessLog::NOT_FOUND_MASKED, 'assignment_not_in_journal']], $this->loggedEvents());
    }

    public function testDeadlineOfAnUnknownAssignmentIsAnsweredAsUnknown(): void
    {
        $this->assignment = null;

        $result = $this->dispatchNewDeadline(self::validDeadlinePost());

        $this->assertAnsweredAsUnknown($result);
        self::assertSame([[AccessLog::NOT_FOUND_MASKED, 'assignment_not_in_journal', self::AID]], $this->loggedEvents('reason', 'aid'));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function assignmentsOtherThanAReviewerOfAJournalPaper(): iterable
    {
        yield 'another journal' => [['RVID' => RVID + 1], 'assignment_not_in_journal'];
        yield 'a section' => [['ITEM' => Episciences_User_Assignment::ITEM_SECTION], 'assignment_not_in_journal'];
        yield 'an editor' => [['ROLEID' => Episciences_User_Assignment::ROLE_EDITOR], 'assignment_role_mismatch'];
    }

    /**
     * @param array<string, mixed> $assignment
     */
    #[DataProvider('assignmentsOtherThanAReviewerOfAJournalPaper')]
    public function testDeadlineIsOnlyChangedForAReviewerOfAJournalPaper(array $assignment, string $reason): void
    {
        $this->assignment = array_merge((array)$this->assignment, $assignment);

        $result = $this->dispatchNewDeadline(self::validDeadlinePost());

        $this->assertAnsweredAsUnknown($result);
        self::assertSame([[AccessLog::NOT_FOUND_MASKED, $reason, self::AID]], $this->loggedEvents('reason', 'aid'));
        foreach ($this->db->selects() as $sql) {
            self::assertStringNotContainsString('`PAPERS`', $sql, 'the paper of the assignment is not loaded');
        }
    }

    public function testDeadlineChangeRequiresTheManagementOfThePaper(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_GUEST_EDITOR]);

        $result = $this->dispatchNewDeadline(self::validDeadlinePost());

        self::assertSame(403, $result->statusCode());
        $json = $result->json();
        self::assertIsArray($json);
        self::assertSame(0, $json['status']);
        self::assertIsString($json['message']);
        self::assertNotSame('', $json['message']);
        self::assertSame('application/json', $result->header('Content-Type'));
        self::assertNull($result->redirectUrl());
        $this->assertNothingWritten();
        self::assertContains([AccessLog::HTTP_FORBIDDEN, 'paper_permissions'], $this->loggedEvents());
    }

    /**
     * @return iterable<string, array{int, string}>
     */
    public static function reviewers(): iterable
    {
        yield 'reviewer without account' => [1, 'reviewer@example.org'];
        yield 'reviewer with an account' => [0, 'account@example.org'];
    }

    #[DataProvider('reviewers')]
    public function testSecretaryChangesTheDeadlineOfAReviewer(int $tmpUser, string $email): void
    {
        $this->assignment = array_merge((array)$this->assignment, ['TMP_USER' => $tmpUser]);

        $result = $this->dispatchNewDeadline(self::validDeadlinePost());

        $this->assertDeadlineChanged($result, $email);
    }

    #[DataProvider('reviewers')]
    public function testAssignedEditorChangesTheDeadlineOfAReviewer(int $tmpUser, string $email): void
    {
        // Editors only manage the papers they are assigned to
        $this->journalSettings['encapsulateEditors'] = '1';
        $this->logInAs([Episciences_Acl::ROLE_EDITOR]);
        $this->editorUid = self::UID;
        $this->assignment = array_merge((array)$this->assignment, ['TMP_USER' => $tmpUser]);

        $result = $this->dispatchNewDeadline(self::validDeadlinePost());

        $this->assertDeadlineChanged($result, $email);
    }

    /**
     * @return iterable<string, array{int, string}>
     */
    public static function papersNoLongerInTheJournal(): iterable
    {
        yield 'deleted' => [Episciences_Paper::STATUS_DELETED, 'Le document demandé a été supprimé par son auteur.'];
        yield 'removed' => [Episciences_Paper::STATUS_REMOVED, 'Le document demandé a été supprimé par la revue.'];
    }

    #[DataProvider('papersNoLongerInTheJournal')]
    public function testDeadlineOfADeletedOrRemovedPaperIsKept(int $status, string $message): void
    {
        $this->paperStatus = $status;

        $result = $this->dispatchNewDeadline(self::validDeadlinePost());

        self::assertSame(403, $result->statusCode());
        $json = $result->json();
        self::assertIsArray($json);
        self::assertSame(0, $json['status']);
        $this->assertNothingWritten();
        self::assertSame([[AccessLog::HTTP_FORBIDDEN, 'deleted_or_removed']], $this->loggedEvents());
        self::assertSame($message, $json['message']);
    }

    public function testDeadlineOfAnOwnSubmissionIsKept(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY], 99);

        $result = $this->dispatchNewDeadline(self::validDeadlinePost());

        self::assertSame(403, $result->statusCode());
        self::assertSame(['status' => 0, 'message' => 'Vous ne pouvez pas modifier un article que vous avez vous-même déposé.'], $result->json());
        $this->assertNothingWritten();
        self::assertSame([[AccessLog::HTTP_FORBIDDEN, 'own_submission']], $this->loggedEvents());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function textFields(): iterable
    {
        yield 'deadline' => ['deadline'];
        yield 'subject' => ['subject'];
        yield 'body' => ['body'];
    }

    #[DataProvider('textFields')]
    public function testDeadlineFormFieldsAreText(string $field): void
    {
        $post = self::validDeadlinePost();
        $post[$field] = [(string)$post[$field]];
        $warnings = [];
        set_error_handler(static function (int $level, string $message) use (&$warnings): bool {
            $warnings[] = $message;
            return true;
        }, E_WARNING | E_NOTICE | E_USER_WARNING | E_USER_NOTICE);
        try {
            $result = $this->dispatchNewDeadline($post);
        } finally {
            restore_error_handler();
        }

        self::assertSame([], $warnings);
        self::assertSame(400, $result->statusCode());
        self::assertSame(['status' => 0, 'message' => 'Invalid request'], $result->json());
        $this->assertNothingWritten();
    }

    /**
     * The mail editor escapes the text it shows once (a name prefilled by the window, or typed): the sent mail shows
     * it as written, never as live HTML, although Episciences_Mail_Sender::send() decodes the HTML body once more
     */
    public function testTheTextOfTheMailEditorStaysTextInTheSentMail(): void
    {
        $post = ['body' => '<p>Dear &lt;a href="https://evil.example"&gt;Ada&lt;/a&gt;, O\'Brien &amp; Co&nbsp;:</p>'] + self::validDeadlinePost();

        $this->dispatchNewDeadline($post);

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
        self::assertSame(1, $paragraph->childNodes->length, 'no element injected in the message');
        self::assertSame("Dear <a href=\"https://evil.example\">Ada</a>, O'Brien & Co\u{a0}:", $paragraph->textContent);
    }

    /**
     * @return array<string, string>
     */
    private static function validDeadlinePost(): array
    {
        return ['deadline' => '2020-01-15', 'subject' => 'Deadline updated', 'body' => 'New deadline'];
    }

    /**
     * @param array<string, mixed> $post
     */
    private function dispatchNewDeadline(array $post, mixed $aid = self::AID): DispatchResult
    {
        $aid = is_int($aid) ? (string)$aid : $aid;

        return $this->dispatch(AdministratepaperController::class, 'savenewdeadline', $this->xhrPostRequest($post, true, ['aid' => $aid]));
    }

    /**
     * An assignment that may not be found is answered as an unknown one: same status, same message
     */
    private function assertAnsweredAsUnknown(DispatchResult $result): void
    {
        self::assertSame(404, $result->statusCode());
        self::assertSame(['status' => 0, 'message' => 'Le document demandé n’existe pas.'], $result->json());
        self::assertNull($result->redirectUrl());
        $this->assertNothingWritten();
    }

    private function assertNothingWritten(): void
    {
        self::assertSame([], $this->db->updates());
        self::assertSame([], $this->db->inserts());
        self::assertSame([], $this->db->deletes());
    }

    /**
     * The new deadline is saved, logged on the paper and sent to the reviewer
     */
    private function assertDeadlineChanged(DispatchResult $result, string $email): void
    {
        self::assertSame(200, $result->statusCode());
        $json = $result->json();
        self::assertIsArray($json);
        self::assertSame(1, $json['status']);
        self::assertSame(self::AID, $json['id']);
        self::assertSame(self::DOCID, (int)$json['docId']);
        self::assertSame([], $this->loggedEvents());

        $updates = $this->db->updates();
        self::assertCount(1, $updates);
        self::assertSame(T_ASSIGNMENTS, $updates[0]['table']);
        self::assertSame('2020-01-15', $updates[0]['values']['DEADLINE']);
        self::assertSame(['ID = ?' => self::AID], $updates[0]['where']);

        $actions = [];
        $mails = [];
        foreach ($this->db->inserts() as $insert) {
            if ($insert['table'] === T_LOGS) {
                $actions[] = $insert['values']['ACTION'];
            } elseif ($insert['table'] === T_MAIL_LOG) {
                $mails[] = $insert['values'];
            }
        }
        self::assertSame([Episciences_Paper_Logger::CODE_NEW_REVIEWING_DEADLINE, Episciences_Paper_Logger::CODE_MAIL_SENT], $actions);
        self::assertCount(1, $mails);
        self::assertStringContainsString($email, (string)$mails[0]['TO']);
        self::assertSame('Deadline updated', $mails[0]['SUBJECT']);
    }

    /**
     * Rows of the assignments: the editor of the paper when the editors are read, else the reviewer assignment
     *
     * @return list<array<string, mixed>>
     */
    private function assignmentRows(string $sql): array
    {
        if (str_contains($sql, "ROLEID = '" . Episciences_User_Assignment::ROLE_EDITOR . "'")
            && $this->assignment !== null && $this->assignment['ROLEID'] !== Episciences_User_Assignment::ROLE_EDITOR) {
            // UID first: the editors are read by fetchAssoc(), keyed by the first column
            return $this->editorUid === null ? [] : [[
                'UID' => $this->editorUid,
                'ID' => 9,
                'RVID' => RVID,
                'ITEMID' => self::DOCID,
                'ITEM' => Episciences_User_Assignment::ITEM_PAPER,
                'TMP_USER' => 0,
                'ROLEID' => Episciences_User_Assignment::ROLE_EDITOR,
                'STATUS' => Episciences_User_Assignment::STATUS_ACTIVE,
                'WHEN' => '2019-12-01 00:00:00',
                'DEADLINE' => null,
            ]];
        }

        return $this->assignment === null ? [] : [$this->assignment];
    }

    /**
     * @param array<int, array<string, mixed>> $accounts accounts of the CAS database, by UID
     */
    private static function accountCache(array $accounts): void
    {
        (new ReflectionProperty(Ccsd_User_Models_UserMapper::class, '_cache'))->setValue(null, $accounts);
    }
}
