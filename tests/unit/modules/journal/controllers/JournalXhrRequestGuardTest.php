<?php

declare(strict_types=1);

namespace unit\modules\journal\controllers;

use CoiController;
use DateTimeImmutable;
use Episciences_Acl;
use Episciences_CommentsManager;
use Episciences_Paper;
use Episciences_Paper_Logger;
use Episciences_Review;
use PaperController;
use ReviewController;
use unit\modules\ControllerTestCase;
use unit\modules\support\WrittenReviewSettings;
use Zend_Controller_Action_Helper_FlashMessenger;
use Zend_Locale;
use Zend_Registry;

/**
 * Behavioral request guard tests for XHR write endpoints in the journal module.
 */
final class JournalXhrRequestGuardTest extends ControllerTestCase
{
    private const int DOCID = 321;
    private const int PAPERID = 320;
    private const int CONFLICT_ID = 77;
    private const int COMMENT_ID = 55;

    private mixed $previousLocale = null;

    public static function setUpBeforeClass(): void
    {
        self::loadController('journal', 'ReviewController');
        self::loadController('journal', 'PaperController');
        self::loadController('journal', 'CoiController');
        self::loadController('journal', 'AdministratepaperController');
    }

    protected function setUp(): void
    {
        $registry = Zend_Registry::getInstance();
        $this->previousLocale = $registry->isRegistered('Zend_Locale') ? $registry->get('Zend_Locale') : null;
        $registry->set('Zend_Locale', new Zend_Locale('en_US'));
        $this->clearFlashMessages();
    }

    protected function tearDown(): void
    {
        $registry = Zend_Registry::getInstance();
        if ($this->previousLocale !== null) {
            $registry->set('Zend_Locale', $this->previousLocale);
        }
        $this->clearFlashMessages();
        $_POST = [];
    }

    private function clearFlashMessages(): void
    {
        $flash = new Zend_Controller_Action_Helper_FlashMessenger();
        foreach (['danger', 'warning', 'success', 'error'] as $namespace) {
            $flash->setNamespace($namespace)->clearCurrentMessages();
            $flash->setNamespace($namespace)->clearMessages();
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function paperRow(int $status = Episciences_Paper::STATUS_SUBMITTED, ?string $publicationDate = null): array
    {
        return [
            'DOCID' => self::DOCID,
            'PAPERID' => self::PAPERID,
            'RVID' => RVID,
            'VID' => 0,
            'SID' => 0,
            'UID' => 999,
            'STATUS' => $status,
            'VERSION' => 1,
            'IDENTIFIER' => 'hal-00000321',
            'REPOID' => 1,
            'FLAG' => 'submitted',
            'WHEN' => '2026-01-01 00:00:00',
            'SUBMISSION_DATE' => '2026-01-01 00:00:00',
            'MODIFICATION_DATE' => '2026-01-01 00:00:00',
            'PUBLICATION_DATE' => $publicationDate ?? '2026-02-01 00:00:00',
        ];
    }

    // ------------------------------------------------------------------
    // ReviewController::assignationmodeAction
    // ------------------------------------------------------------------

    public function testAssignationModeRejectsGetAndNonXhrPost(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $this->givenJournal([
            Episciences_Review::SETTING_SYSTEM_AUTO_EDITORS_ASSIGNMENT => Episciences_Review::ASSIGNMENT_EDITORS_MODE['predefined'],
        ]);

        $getResult = $this->dispatch(ReviewController::class, 'assignationmode', $this->getRequest());
        self::assertSame(405, $getResult->statusCode());

        $nonXhrPost = $this->dispatch(
            ReviewController::class,
            'assignationmode',
            $this->postRequest(['editors_assignment_mode' => 'advanced'], true)
        );
        self::assertSame(405, $nonXhrPost->statusCode());
        self::assertSame([], $this->db->inserts());
        self::assertSame([], $this->db->updates());
    }

    public function testAssignationModeRejectsMissingOrInvalidRequestToken(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $this->givenJournal([
            Episciences_Review::SETTING_SYSTEM_AUTO_EDITORS_ASSIGNMENT => Episciences_Review::ASSIGNMENT_EDITORS_MODE['predefined'],
        ]);

        $missing = $this->dispatch(
            ReviewController::class,
            'assignationmode',
            $this->xhrPostRequest(['editors_assignment_mode' => 'advanced'], false)
        );
        self::assertSame(403, $missing->statusCode());

        $invalidRequest = $this->xhrPostRequest(['editors_assignment_mode' => 'advanced'], false);
        $invalidRequest->setHeader('X-CSRF-Token', 'invalid-token');
        $invalid = $this->dispatch(ReviewController::class, 'assignationmode', $invalidRequest);
        self::assertSame(403, $invalid->statusCode());

        self::assertSame([], $this->db->inserts());
        self::assertSame([], $this->db->updates());
    }

    public function testAssignationModeAcceptsValidXhrPostWithRequestToken(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $this->givenJournal([
            Episciences_Review::SETTING_SYSTEM_AUTO_EDITORS_ASSIGNMENT => Episciences_Review::ASSIGNMENT_EDITORS_MODE['predefined'],
        ]);

        $result = $this->dispatch(
            ReviewController::class,
            'assignationmode',
            $this->xhrPostRequest(['editors_assignment_mode' => Episciences_Review::ASSIGNMENT_EDITORS_MODE['advanced']], true)
        );

        self::assertSame(200, $result->statusCode());
        $writtenSettings = WrittenReviewSettings::from($this->db);
        self::assertSame(
            Episciences_Review::ASSIGNMENT_EDITORS_MODE['advanced'],
            $writtenSettings[Episciences_Review::SETTING_SYSTEM_AUTO_EDITORS_ASSIGNMENT] ?? null
        );
    }

    // ------------------------------------------------------------------
    // PaperController::savemasterfileAction
    // ------------------------------------------------------------------

    public function testSaveMasterFileRejectsMissingOrInvalidRequestToken(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $this->givenJournal();

        $missing = $this->dispatch(
            PaperController::class,
            'savemasterfile',
            $this->xhrPostRequest(['docid' => (string)self::DOCID, 'master-file' => '99'], false)
        );
        self::assertSame(403, $missing->statusCode());
        self::assertSame('{"success":false}', $missing->output);

        $invalidRequest = $this->xhrPostRequest(['docid' => (string)self::DOCID, 'master-file' => '99'], false);
        $invalidRequest->setHeader('X-CSRF-Token', 'invalid-token');
        $invalid = $this->dispatch(PaperController::class, 'savemasterfile', $invalidRequest);
        self::assertSame(403, $invalid->statusCode());
        self::assertSame('{"success":false}', $invalid->output);

        self::assertSame([], $this->db->updates());
    }

    // ------------------------------------------------------------------
    // CoiController::deleteAction
    // ------------------------------------------------------------------

    public function testCoiDeleteRejectsMissingOrInvalidRequestToken(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $this->givenJournal();

        $missing = $this->dispatch(
            CoiController::class,
            'delete',
            $this->xhrPostRequest(['ajax' => '1', 'conflictId' => (string)self::CONFLICT_ID, 'docId' => (string)self::DOCID], false)
        );
        self::assertSame(403, $missing->statusCode());
        self::assertSame('', $missing->output);

        $invalidRequest = $this->xhrPostRequest(
            ['ajax' => '1', 'conflictId' => (string)self::CONFLICT_ID, 'docId' => (string)self::DOCID],
            false
        );
        $invalidRequest->setHeader('X-CSRF-Token', 'invalid-token');
        $invalid = $this->dispatch(CoiController::class, 'delete', $invalidRequest);
        self::assertSame(403, $invalid->statusCode());
        self::assertSame('', $invalid->output);

        self::assertSame([], $this->db->deletes());
    }

    public function testCoiDeleteAcceptsValidXhrPostWithRequestToken(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $this->givenJournal();
        $this->db->respondTo('/FROM `PAPERS`/', [$this->paperRow()]);
        $this->db->respondTo('/FROM `' . T_PAPER_CONFLICTS . '`/', [[
            'cid' => self::CONFLICT_ID,
            'paper_id' => self::PAPERID,
            'by' => self::UID,
            'answer' => 'no',
            'message' => '',
            'date' => '2026-01-01 00:00:00',
        ]]);

        $result = $this->dispatch(
            CoiController::class,
            'delete',
            $this->xhrPostRequest(['ajax' => '1', 'conflictId' => (string)self::CONFLICT_ID, 'docId' => (string)self::DOCID], true)
        );

        self::assertSame(200, $result->statusCode());
        self::assertSame('1', $result->output);
        self::assertNotEmpty($this->db->deletes());
        $logInserts = array_filter(
            $this->db->inserts(),
            static fn(array $insert): bool => $insert['table'] === T_LOGS
        );
        self::assertCount(1, $logInserts);
    }

    // ------------------------------------------------------------------
    // AdministratepaperController::savepublicationdateAction
    // ------------------------------------------------------------------

    public function testSavePublicationDateRejectsGetNonXhrAndInvalidToken(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $this->givenJournal();

        $getResult = $this->dispatch(\AdministratepaperController::class, 'savepublicationdate', $this->getRequest(['docid' => self::DOCID]));
        self::assertSame(405, $getResult->statusCode());

        $nonXhrPost = $this->dispatch(
            \AdministratepaperController::class,
            'savepublicationdate',
            $this->postRequest(['docid' => (string)self::DOCID], true)
        );
        self::assertSame(405, $nonXhrPost->statusCode());

        $missingToken = $this->dispatch(
            \AdministratepaperController::class,
            'savepublicationdate',
            $this->xhrPostRequest(['docid' => (string)self::DOCID], false)
        );
        self::assertSame(403, $missingToken->statusCode());

        $invalidRequest = $this->xhrPostRequest(['docid' => (string)self::DOCID], false);
        $invalidRequest->setHeader('X-CSRF-Token', 'invalid-token');
        $invalidToken = $this->dispatch(\AdministratepaperController::class, 'savepublicationdate', $invalidRequest);
        self::assertSame(403, $invalidToken->statusCode());

        self::assertSame([], $this->db->updates());
    }

    public function testSavePublicationDateAcceptsValidXhrPostWithRequestToken(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $this->givenJournal();

        $today = (new DateTimeImmutable('today'))->format('Y-m-d');
        $yesterday = (new DateTimeImmutable('yesterday'))->format('Y-m-d');

        $this->db->respondTo('/FROM `PAPERS`/', [
            $this->paperRow(Episciences_Paper::STATUS_PUBLISHED, $today . ' 00:00:00'),
        ]);
        $this->db->respondTo('/FROM `' . T_LOGS . '`/', [[
            'DATE' => $yesterday . ' 00:00:00',
            'STATUS' => Episciences_Paper::STATUS_ACCEPTED,
            'ACTION' => Episciences_Paper_Logger::CODE_STATUS,
        ]]);

        $result = $this->dispatch(
            \AdministratepaperController::class,
            'savepublicationdate',
            $this->xhrPostRequest([
                'docid' => (string)self::DOCID,
                'publication-date-value-' . self::DOCID => $today,
            ], true)
        );

        self::assertSame(200, $result->statusCode());
        self::assertNotSame('', $result->output);
        self::assertNotSame('0', $result->output);
    }

    // ------------------------------------------------------------------
    // AdministratepaperController::updaterevisiondeadlineAction
    // ------------------------------------------------------------------

    public function testUpdateRevisionDeadlineRejectsGetNonXhrAndInvalidToken(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $this->givenJournal();

        $getResult = $this->dispatch(\AdministratepaperController::class, 'updaterevisiondeadline', $this->getRequest(['docid' => self::DOCID]));
        self::assertSame(405, $getResult->statusCode());

        $nonXhrPost = $this->dispatch(
            \AdministratepaperController::class,
            'updaterevisiondeadline',
            $this->postRequest(['docid' => (string)self::DOCID], true)
        );
        self::assertSame(405, $nonXhrPost->statusCode());

        $missingToken = $this->dispatch(
            \AdministratepaperController::class,
            'updaterevisiondeadline',
            $this->xhrPostRequest(['docid' => (string)self::DOCID], false)
        );
        self::assertSame(403, $missingToken->statusCode());

        $invalidRequest = $this->xhrPostRequest(['docid' => (string)self::DOCID], false);
        $invalidRequest->setHeader('X-CSRF-Token', 'invalid-token');
        $invalidToken = $this->dispatch(\AdministratepaperController::class, 'updaterevisiondeadline', $invalidRequest);
        self::assertSame(403, $invalidToken->statusCode());

        self::assertSame([], $this->db->updates());
    }

    public function testUpdateRevisionDeadlineRejectsCommentFromAnotherDocument(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $this->givenJournal();

        $currentDeadline = (new DateTimeImmutable('+2 days'))->format('Y-m-d');
        $newDeadline = (new DateTimeImmutable('+5 days'))->format('Y-m-d');

        $this->db->respondTo('/FROM `PAPERS`/', [
            $this->paperRow(Episciences_Paper::STATUS_WAITING_FOR_MINOR_REVISION),
        ]);
        $this->db->respondTo('/FROM `' . T_PAPER_COMMENTS . '`/', [[
            'PCID' => self::COMMENT_ID,
            'DOCID' => self::DOCID + 1,
            'TYPE' => Episciences_CommentsManager::TYPE_REVISION_REQUEST,
            'DEADLINE' => $currentDeadline,
            'OPTIONS' => json_encode(['deadline' => $currentDeadline]),
        ]]);

        $result = $this->dispatch(
            \AdministratepaperController::class,
            'updaterevisiondeadline',
            $this->xhrPostRequest([
                'docid' => (string)self::DOCID,
                'pcid' => (string)self::COMMENT_ID,
                'revision-deadline-value-' . self::DOCID => $newDeadline,
            ], true)
        );

        self::assertSame(403, $result->statusCode());
        self::assertSame([], $this->db->updates());
    }

    public function testUpdateRevisionDeadlineAcceptsValidXhrPostWithMatchingComment(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $this->givenJournal();

        $currentDeadline = (new DateTimeImmutable('+2 days'))->format('Y-m-d');
        $newDeadline = (new DateTimeImmutable('+5 days'))->format('Y-m-d');

        $this->db->respondTo('/FROM `PAPERS`/', [
            $this->paperRow(Episciences_Paper::STATUS_WAITING_FOR_MINOR_REVISION),
        ]);
        $this->db->respondTo('/FROM `' . T_PAPER_COMMENTS . '`/', [[
            'PCID' => self::COMMENT_ID,
            'PARENTID' => null,
            'TYPE' => Episciences_CommentsManager::TYPE_REVISION_REQUEST,
            'DOCID' => self::DOCID,
            'UID' => self::UID,
            'COMMENT' => 'Please revise',
            'FILE' => null,
            'WHEN' => '2026-01-01 00:00:00',
            'DEADLINE' => $currentDeadline,
            'OPTIONS' => json_encode(['deadline' => $currentDeadline]),
        ]]);

        $result = $this->dispatch(
            \AdministratepaperController::class,
            'updaterevisiondeadline',
            $this->xhrPostRequest([
                'docid' => (string)self::DOCID,
                'pcid' => (string)self::COMMENT_ID,
                'revision-deadline-value-' . self::DOCID => $newDeadline,
            ], true)
        );

        self::assertSame(200, $result->statusCode());
        self::assertNotSame('', $result->output);
        $commentUpdates = array_filter(
            $this->db->updates(),
            static fn(array $update): bool => $update['table'] === T_PAPER_COMMENTS
        );
        self::assertCount(1, $commentUpdates);
        $updatedValues = array_values($commentUpdates)[0]['values'];
        self::assertSame($newDeadline, $updatedValues['DEADLINE'] ?? null);
    }
}
