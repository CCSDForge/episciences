<?php

declare(strict_types=1);

namespace unit\modules\journal\controllers;

use AdministratemailController;
use Episciences\Security\AccessLog;
use Episciences_Acl;
use Episciences_Mail_Reminder;
use PHPUnit\Framework\Attributes\DataProvider;
use unit\library\Episciences\Security\SecurityLogCaptureTrait;
use unit\modules\ControllerTestCase;
use unit\modules\support\DispatchResult;
use Zend_Controller_Action_HelperBroker;
use Zend_Controller_Request_HttpTestCase;
use Zend_Locale;
use Zend_Registry;

require_once dirname(__DIR__, 3) . '/library/Episciences/Security/SecurityLogCaptureTrait.php';

/**
 * Mail templates, automatic reminders and sent mails of the current journal.
 *
 * Each lookup answers only for the requested id of the requested journal: one record of the
 * journal, one record of another journal, and an id of no record.
 */
final class AdministratemailRecordsOfJournalTest extends ControllerTestCase
{
    use SecurityLogCaptureTrait;

    private const int OTHER_RVID = RVID + 1;

    private const int OWN_TEMPLATE = 907;
    private const int OTHER_TEMPLATE = 908;
    private const int OWN_REMINDER = 917;
    private const int OTHER_REMINDER = 918;
    private const int OWN_MAIL = 927;
    private const int OTHER_MAIL = 928;
    private const int UNKNOWN_ID = 999;

    /** @var list<string> */
    private array $addedRegistryKeys = [];

    /** @var array{dirs: list<string>, files: array<string, array{string, int}>} journal translation files before the test */
    private array $languageFiles = ['dirs' => [], 'files' => []];

    public static function setUpBeforeClass(): void
    {
        self::loadController('journal', 'AdministratemailController');
    }

    protected function setUp(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $_SESSION['FlashMessenger'] = [];
        // the view is shared by the dispatches: start each test without the values of the previous one
        Zend_Controller_Action_HelperBroker::getStaticHelper('viewRenderer')->view?->clearVars();

        foreach (['Zend_Locale' => new Zend_Locale('en'), 'languages' => ['en', 'fr']] as $key => $value) {
            if (!Zend_Registry::isRegistered($key)) {
                Zend_Registry::set($key, $value);
                $this->addedRegistryKeys[] = $key;
            }
        }

        // saving or deleting a reminder rewrites the journal translation files: put them back after the test
        $this->languageFiles = self::languageFiles();

        $this->givenJournal();
        $this->givenTemplates();
        $this->givenReminders();
        $this->givenMails();
    }

    protected function tearDown(): void
    {
        foreach ($this->addedRegistryKeys as $key) {
            Zend_Registry::getInstance()->offsetUnset($key);
        }
        $this->addedRegistryKeys = [];
        $this->restoreLanguageFiles();
    }

    /**
     * Directories and files (content, modification time) of the journal translations.
     *
     * @return array{dirs: list<string>, files: array<string, array{string, int}>}
     */
    private static function languageFiles(): array
    {
        $tree = ['dirs' => [], 'files' => []];
        if (!is_dir(REVIEW_LANG_PATH)) {
            return $tree;
        }

        $entries = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator(REVIEW_LANG_PATH, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST
        );
        foreach ($entries as $path => $entry) {
            if ($entry->isDir()) {
                $tree['dirs'][] = (string)$path;
            } else {
                $tree['files'][(string)$path] = [(string)file_get_contents((string)$path), (int)filemtime((string)$path)];
            }
        }

        return $tree;
    }

    private function restoreLanguageFiles(): void
    {
        $now = self::languageFiles();

        foreach (array_diff_key($now['files'], $this->languageFiles['files']) as $path => $file) {
            unlink($path);
        }
        foreach ($this->languageFiles['files'] as $path => [$content, $mtime]) {
            if (($now['files'][$path][0] ?? null) !== $content) {
                file_put_contents($path, $content);
            }
            touch($path, $mtime);
        }
        $addedDirs = array_diff($now['dirs'], $this->languageFiles['dirs']);
        usort($addedDirs, static fn(string $a, string $b): int => strlen($b) <=> strlen($a));
        foreach ($addedDirs as $dir) {
            rmdir($dir);
        }
    }

    // ------------------------------------------------------------------
    // Programmed rows
    // ------------------------------------------------------------------

    /**
     * @return array{int, int}|null id and journal asked by the query, null when it does not ask for both
     */
    private static function requestedIdAndJournal(string $sql): ?array
    {
        if (
            preg_match("/\\(ID = '?(\\d+)'?\\s*\\)/", $sql, $idMatch) !== 1
            || preg_match("/RVID = '?(\\d+)'?\\)/", $sql, $rvidMatch) !== 1
        ) {
            return null;
        }

        return [(int)$idMatch[1], (int)$rvidMatch[1]];
    }

    private function givenTemplates(): void
    {
        $templates = [self::OWN_TEMPLATE => RVID, self::OTHER_TEMPLATE => self::OTHER_RVID];

        $this->db->respondTo('/FROM `MAIL_TEMPLATE`/', static function (string $sql) use ($templates): array {
            $asked = self::requestedIdAndJournal($sql);
            if ($asked === null || !str_contains($sql, 'RVID IS NULL OR')) {
                return [];
            }
            [$id, $rvid] = $asked;

            return ($templates[$id] ?? null) === $rvid
                ? [['ID' => $id, 'PARENTID' => 1, 'RVID' => $rvid, 'RVCODE' => 'unittests', 'KEY' => 'custom_user_registration', 'TYPE' => 0, 'POSITION' => 1]]
                : [];
        });
    }

    private function givenReminders(): void
    {
        $reminders = [self::OWN_REMINDER => RVID, self::OTHER_REMINDER => self::OTHER_RVID];

        // the save checks that the reminder still exists right before writing: it never does here,
        // so that the save stops before writing the journal translation files
        $this->db->respondTo('/^SELECT 1 FROM REMINDERS/', []);
        $this->db->respondTo('/FROM `REMINDERS`/', static function (string $sql) use ($reminders): array {
            $asked = self::requestedIdAndJournal($sql);
            if ($asked === null) {
                return [];
            }
            [$id, $rvid] = $asked;

            return ($reminders[$id] ?? null) === $rvid
                ? [['ID' => $id, 'RVID' => $rvid, 'TYPE' => Episciences_Mail_Reminder::TYPE_UNANSWERED_INVITATION, 'RECIPIENT' => Episciences_Acl::ROLE_REVIEWER, 'DELAY' => 7, 'REPETITION' => 0]]
                : [];
        });
    }

    private function givenMails(): void
    {
        $mails = [self::OWN_MAIL => RVID, self::OTHER_MAIL => self::OTHER_RVID];

        $this->db->respondTo('/FROM `MAIL_LOG`/', static function (string $sql) use ($mails): array {
            if (str_contains($sql, 'COUNT(*)')) {
                $asked = self::requestedIdAndJournal($sql);
                $found = $asked !== null && ($mails[$asked[0]] ?? null) === $asked[1];

                return [['count' => $found ? 1 : 0]];
            }

            if (preg_match("/\\(ID = '?(\\d+)'?\\)/", $sql, $idMatch) !== 1 || !isset($mails[(int)$idMatch[1]])) {
                return [];
            }

            return [[
                'ID' => (int)$idMatch[1], 'RVID' => $mails[(int)$idMatch[1]], 'DOCID' => null, 'UID' => self::UID,
                'FROM' => 'Unit tests journal@example.org', 'REPLYTO' => '', 'TO' => 'Ada Lovelace ada@example.org',
                'CC' => '', 'BCC' => '', 'SUBJECT' => 'Your submission ' . $idMatch[1], 'CONTENT' => '<p>Thank you.</p>',
                'WHEN' => '2026-01-05 10:00:00',
            ]];
        });
    }

    // ------------------------------------------------------------------
    // Requests and assertions
    // ------------------------------------------------------------------

    private static function xhr(Zend_Controller_Request_HttpTestCase $request): Zend_Controller_Request_HttpTestCase
    {
        $request->setHeader('X-Requested-With', 'XMLHttpRequest');

        return $request;
    }

    private function editTemplate(mixed $id): DispatchResult
    {
        return $this->dispatch(AdministratemailController::class, 'edittemplate', $this->xhrPostRequest(['id' => $id]));
    }

    private function editReminder(mixed $id): DispatchResult
    {
        return $this->dispatch(AdministratemailController::class, 'editreminder', $this->xhrPostRequest(['id' => $id]));
    }

    private function saveReminder(mixed $id): DispatchResult
    {
        $post = ['type' => '0', 'recipient' => 'reviewer', 'delay' => '7', 'repetition' => '0'];

        return $this->dispatch(AdministratemailController::class, 'savereminder', $this->xhrPostRequest($post, true, ['id' => $id]));
    }

    private function deleteReminder(mixed $id): DispatchResult
    {
        return $this->dispatch(AdministratemailController::class, 'deletereminder', $this->xhrPostRequest([], true, ['id' => $id]));
    }

    private function viewMail(mixed $id): DispatchResult
    {
        return $this->dispatch(AdministratemailController::class, 'view', $this->xhrPostRequest(['id' => $id]));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function actionsReadingAnId(): array
    {
        return [
            'template form' => ['editTemplate'],
            'reminder form' => ['editReminder'],
            'reminder save' => ['saveReminder'],
            'reminder deletion' => ['deleteReminder'],
            'sent mail' => ['viewMail'],
        ];
    }

    /**
     * @return array<string, array{string, int, int, string}>
     */
    public static function recordsOfAnotherJournal(): array
    {
        return [
            'template form' => ['editTemplate', self::OTHER_TEMPLATE, self::OWN_TEMPLATE, 'template_not_in_journal'],
            'reminder form' => ['editReminder', self::OTHER_REMINDER, self::OWN_REMINDER, 'reminder_not_in_journal'],
            'reminder save' => ['saveReminder', self::OTHER_REMINDER, self::OWN_REMINDER, 'reminder_not_in_journal'],
            'reminder deletion' => ['deleteReminder', self::OTHER_REMINDER, self::OWN_REMINDER, 'reminder_not_in_journal'],
            'sent mail' => ['viewMail', self::OTHER_MAIL, self::OWN_MAIL, 'mail_not_in_journal'],
        ];
    }

    private function assertNotFoundWithoutChange(DispatchResult $result, string $reason): void
    {
        self::assertSame(404, $result->statusCode());
        self::assertNull($result->redirectUrl());
        self::assertSame([], $_SESSION['FlashMessenger'] ?? []);
        self::assertSame([], $this->db->inserts());
        self::assertSame([], $this->db->updates());
        self::assertSame([], $this->db->deletes());
        self::assertSame([[AccessLog::NOT_FOUND_MASKED, $reason]], $this->loggedEvents());
        $shown = array_intersect_key($result->view?->getVars() ?? [], array_flip(['form', 'reminder', 'reminderForm', 'mail']));
        self::assertSame([], array_filter($shown), 'nothing given to the view script');
    }

    // ------------------------------------------------------------------
    // Records of the journal, of another journal, unknown, invalid ids
    // ------------------------------------------------------------------

    #[DataProvider('recordsOfAnotherJournal')]
    public function testRecordOfAnotherJournalIsAnsweredAsUnknown(string $call, int $otherId, int $ownId, string $reason): void
    {
        $this->assertNotFoundWithoutChange($this->$call((string)$otherId), $reason);
    }

    #[DataProvider('recordsOfAnotherJournal')]
    public function testUnknownRecordIsAnsweredAsUnknown(string $call, int $otherId, int $ownId, string $reason): void
    {
        $this->assertNotFoundWithoutChange($this->$call((string)self::UNKNOWN_ID), $reason);
    }

    /**
     * @return iterable<string, array{string, int, int, string, mixed}>
     */
    public static function invalidIdsPerAction(): iterable
    {
        $invalidIds = [
            'array value' => [(string)self::OWN_REMINDER],
            'negative integer' => '-' . self::OWN_REMINDER,
            'zero' => '0',
            'non-numeric text' => self::OWN_REMINDER . 'abc',
        ];
        foreach (self::recordsOfAnotherJournal() as $action => $row) {
            foreach ($invalidIds as $label => $id) {
                yield $action . ', ' . $label => [...$row, $id];
            }
        }
    }

    #[DataProvider('invalidIdsPerAction')]
    public function testInvalidIdIsAnsweredAsUnknownWithoutLookup(string $call, int $otherId, int $ownId, string $reason, mixed $id): void
    {
        $result = $this->$call($id);

        $this->assertNotFoundWithoutChange($result, $reason);
        self::assertSame([], preg_grep('/FROM `(MAIL_TEMPLATE|REMINDERS|MAIL_LOG)`/', $this->db->selects()));
    }

    public function testTemplateOfTheJournalOpensItsForm(): void
    {
        $result = $this->editTemplate((string)self::OWN_TEMPLATE);

        self::assertSame(200, $result->statusCode());
        self::assertNotNull($result->view?->form);
        self::assertSame([], $this->loggedEvents());
    }

    public function testReminderOfTheJournalOpensItsForm(): void
    {
        $result = $this->editReminder((string)self::OWN_REMINDER);

        self::assertSame(200, $result->statusCode());
        self::assertSame(self::OWN_REMINDER, (int)$result->view?->reminder->getId());
        self::assertSame([], $this->loggedEvents());
    }

    public function testReminderFormWithoutIdCreatesAReminder(): void
    {
        $result = $this->dispatch(AdministratemailController::class, 'editreminder', $this->xhrPostRequest());

        self::assertSame(200, $result->statusCode());
        self::assertSame([], preg_grep('/FROM `REMINDERS`/', $this->db->selects()));
        self::assertSame([], $this->loggedEvents());
    }

    public function testReminderOfTheJournalIsPassedToTheSave(): void
    {
        $result = $this->saveReminder((string)self::OWN_REMINDER);

        self::assertSame([], $this->loggedEvents());
        $saveChecks = array_values(array_filter(
            $this->db->queries(),
            static fn(array $query): bool => str_starts_with($query['sql'], 'SELECT 1 FROM REMINDERS')
        ));
        self::assertCount(1, $saveChecks);
        self::assertSame([self::OWN_REMINDER, RVID], array_map('intval', $saveChecks[0]['bind']));
        self::assertSame(403, $result->statusCode(), 'the reminder is gone at save time: the save reports a failure');
    }

    public function testReminderOfTheJournalIsDeleted(): void
    {
        $result = $this->deleteReminder((string)self::OWN_REMINDER);

        self::assertSame(200, $result->statusCode());
        self::assertSame([], $this->loggedEvents());
        self::assertCount(1, $this->db->deletes());
        self::assertSame(['ID = ?' => self::OWN_REMINDER, 'RVID = ?' => RVID], $this->db->deletes()[0]['where']);
    }

    public function testReminderOfTheJournalAlreadyGoneIsAnsweredAsUnknown(): void
    {
        $this->db->setAffectedRows(0);

        $result = $this->deleteReminder((string)self::OWN_REMINDER);

        self::assertSame(404, $result->statusCode());
        self::assertNull($result->redirectUrl());
        self::assertCount(1, $this->db->deletes());
        self::assertSame(['ID = ?' => self::OWN_REMINDER, 'RVID = ?' => RVID], $this->db->deletes()[0]['where']);
    }

    /**
     * @return array<string, array{array<string, string>}>
     */
    public static function requestsWithoutReminderId(): array
    {
        return [
            'no id' => [[]],
            'empty id' => [['id' => '']],
        ];
    }

    /**
     * @param array<string, string> $params
     */
    #[DataProvider('requestsWithoutReminderId')]
    public function testReminderSavedWithoutIdIsCreatedInTheJournal(array $params): void
    {
        $post = ['type' => (string)Episciences_Mail_Reminder::TYPE_UNANSWERED_INVITATION, 'recipient' => Episciences_Acl::ROLE_REVIEWER, 'delay' => '7', 'repetition' => '0'];

        $result = $this->dispatch(AdministratemailController::class, 'savereminder', $this->xhrPostRequest($post, true, $params));

        self::assertSame(200, $result->statusCode());
        self::assertSame('1', $result->body());
        self::assertSame([], $this->db->updates());
        self::assertCount(1, $this->db->inserts());
        self::assertSame(RVID, (int)$this->db->inserts()[0]['values']['RVID']);
        self::assertSame(7, $this->db->inserts()[0]['values']['DELAY']);
        self::assertSame([], preg_grep('/FROM `REMINDERS`/', $this->db->selects()));
        self::assertSame([], $this->loggedEvents());
    }

    public function testSentMailOfTheJournalIsShown(): void
    {
        $result = $this->viewMail((string)self::OWN_MAIL);

        self::assertSame(200, $result->statusCode());
        self::assertSame('Your submission ' . self::OWN_MAIL, $result->view?->mail['Subject'] ?? null);
        self::assertSame([], $this->loggedEvents());
    }

    // ------------------------------------------------------------------
    // Template form: requests from the page script only
    // ------------------------------------------------------------------

    /**
     * @return array<string, array{\Closure(self): Zend_Controller_Request_HttpTestCase, string}>
     */
    public static function templateFormRequestsOutsideOfTheScript(): array
    {
        return [
            'page request' => [static fn(self $test): Zend_Controller_Request_HttpTestCase => $test->postRequest(['id' => (string)self::OWN_TEMPLATE]), 'not_xhr'],
            'script GET request' => [static fn(self $test): Zend_Controller_Request_HttpTestCase => self::xhr($test->getRequest(['id' => (string)self::OWN_TEMPLATE])), 'not_post'],
        ];
    }

    /**
     * @param \Closure(self): Zend_Controller_Request_HttpTestCase $request
     */
    #[DataProvider('templateFormRequestsOutsideOfTheScript')]
    public function testTemplateFormAnswersOnlyThePageScript(\Closure $request, string $reason): void
    {
        $result = $this->dispatch(AdministratemailController::class, 'edittemplate', $request($this));

        self::assertSame(403, $result->statusCode());
        self::assertNull($result->redirectUrl());
        self::assertSame([], $_SESSION['FlashMessenger'] ?? []);
        self::assertSame([], $this->db->selects());
        self::assertSame([[AccessLog::ACL_DENIED, $reason]], $this->loggedEvents());
    }

    public function testTemplateFormRequiresTheTemplateEditingRole(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_EDITOR]);

        $result = $this->editTemplate((string)self::OWN_TEMPLATE);

        self::assertSame(403, $result->statusCode());
        self::assertNull($result->redirectUrl());
        self::assertSame([], $_SESSION['FlashMessenger'] ?? []);
        self::assertSame([], preg_grep('/FROM `MAIL_TEMPLATE`/', $this->db->selects()));
        self::assertSame([[AccessLog::ACL_DENIED, 'role_check']], $this->loggedEvents());
    }
}
