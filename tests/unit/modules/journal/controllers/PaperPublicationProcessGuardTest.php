<?php

declare(strict_types=1);

namespace unit\modules\journal\controllers;

use Episciences_Acl;
use Episciences_Csrf_Helper;
use Episciences_Paper;
use Episciences_User_AssignmentsManager;
use PaperController;
use RuntimeException;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use unit\library\Episciences\Security\SecurityLogCaptureTrait;
use unit\modules\ControllerTestCase;
use unit\modules\support\PendingReviewerInvitationTrait;
use Zend_Controller_Front;
use Zend_Db_Adapter_Abstract;
use Zend_Db_Table_Abstract;
use Zend_Locale;
use Zend_Registry;

/**
 * Behavioral tests for POST + CSRF request checks on:
 * - PaperController::abandonpublicationprocessAction
 * - PaperController::continuepublicationprocessAction
 */
final class PaperPublicationProcessGuardTest extends ControllerTestCase
{
    use PendingReviewerInvitationTrait;
    use SecurityLogCaptureTrait;

    private const DOCID = 78;
    private const PAPER_OWNER_UID = 999;
    private const STAFF_REVIEWER_UID = 999401;

    /** The adapter of the test database, before the recording adapter replaces it */
    private static ?Zend_Db_Adapter_Abstract $testDatabase = null;

    public static function setUpBeforeClass(): void
    {
        self::$testDatabase = Zend_Db_Table_Abstract::getDefaultAdapter();
        self::loadController('journal', 'PaperController');
    }

    protected function setUp(): void
    {
        $this->givenJournal();
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
    }

    private function givenPaper(int $status = Episciences_Paper::STATUS_SUBMITTED, ?string $record = null): void
    {
        $this->db->respondTo('/FROM `PAPERS`/', [[
            'DOCID' => self::DOCID,
            'PAPERID' => self::DOCID,
            'RVID' => RVID,
            'VID' => 0,
            'SID' => 0,
            'UID' => self::PAPER_OWNER_UID,
            'STATUS' => $status,
            'VERSION' => 1,
            'IDENTIFIER' => '1234',
            'REPOID' => 1,
            'FLAG' => 'submitted',
            'RECORD' => $record,
            'WHEN' => '2026-01-01 00:00:00',
            'SUBMISSION_DATE' => '2026-01-01 00:00:00',
            'MODIFICATION_DATE' => '2026-01-01 00:00:00',
            'PUBLICATION_DATE' => null,
        ]]);
    }

    private function assertCsrfFailureLogged(): void
    {
        self::assertSame(['csrf_failed'], array_column($this->loggedEvents(), 0));
    }

    private function assertNothingWritten(): void
    {
        self::assertSame([], $this->db->inserts());
        self::assertSame([], $this->db->updates());
        self::assertSame([], $this->db->deletes());
    }

    // ------------------------------------------------------------------
    // abandonpublicationprocessAction
    // ------------------------------------------------------------------

    public function testAbandonRejectsPostWithoutToken(): void
    {
        $this->givenPaper();
        $this->requestToken();

        $request = $this->postRequest([
            'docid' => (string)self::DOCID,
            'doaction' => '1',
        ], false);

        $result = $this->dispatch(PaperController::class, 'abandonpublicationprocess', $request);

        self::assertSame(403, $result->statusCode());
        $payload = $result->json();
        self::assertSame(['error' => Episciences_Csrf_Helper::EXPIRED_REQUEST_TOKEN_MESSAGE], $payload);
        self::assertSame('application/json', $result->header('Content-Type'));
        $this->assertCsrfFailureLogged();
        $this->assertNothingWritten();
    }

    public function testAbandonRejectsPostWithInvalidToken(): void
    {
        $this->givenPaper();
        $this->requestToken();

        $request = $this->postRequest([
            'docid' => (string)self::DOCID,
            'doaction' => '1',
            'csrf_token' => 'invalid-token',
        ], false);

        $result = $this->dispatch(PaperController::class, 'abandonpublicationprocess', $request);

        self::assertSame(403, $result->statusCode());
        $payload = $result->json();
        self::assertSame(['error' => Episciences_Csrf_Helper::EXPIRED_REQUEST_TOKEN_MESSAGE], $payload);
        self::assertSame('application/json', $result->header('Content-Type'));
        $this->assertCsrfFailureLogged();
        $this->assertNothingWritten();
    }

    public function testAbandonGetRendersConfirmationModalData(): void
    {
        $this->givenPaper();

        $request = $this->getRequest(['docid' => (string)self::DOCID]);
        $result = $this->dispatch(PaperController::class, 'abandonpublicationprocess', $request);

        self::assertSame(200, $result->statusCode());
        $view = $result->view;
        self::assertNotNull($view);
        self::assertSame(self::DOCID, $view->docid);
        self::assertNotEmpty($view->message);
        $this->assertNothingWritten();
    }

    public function testAbandonCancelsThePendingReviewerInvitations(): void
    {
        $this->givenDefaultRoute();
        $this->givenPaper(record: self::RECORD_WITH_AUTHOR);
        $this->givenPendingReviewerInvitation(self::DOCID);

        $request = $this->postRequest(['docid' => (string)self::DOCID, 'doaction' => '1'], true);
        $result = $this->dispatch(PaperController::class, 'abandonpublicationprocess', $request);

        self::assertSame(200, $result->statusCode());
        self::assertSame('true', $result->body());
        $this->assertPendingReviewerInvitationCancelled(self::DOCID);
    }

    /**
     * A review added by the editorial staff (e.g. a report received by e-mail) has no invitation: the abandonment keeps
     * it, so that it can be finished if the publication process continues.
     * The reviewers are selected in the test database (rolled back), the writes of the action are only recorded.
     */
    public function testAbandonKeepsTheReviewersAddedByTheStaffWithoutInvitation(): void
    {
        $database = self::$testDatabase;
        if ($database === null) {
            self::markTestSkipped('No database adapter available.');
        }

        $this->givenDefaultRoute();
        $this->givenPaper(record: self::RECORD_WITH_AUTHOR);
        Zend_Registry::set('Zend_Locale', new Zend_Locale('en'));
        $this->db->respondTo(
            '/`(USER_ASSIGNMENT|USER_INVITATION|USER_TMP)`/',
            static fn(string $sql, array $bind): array => array_values($database->fetchAll($sql, $bind))
        );

        $database->beginTransaction();

        try {
            $invitedUid = $this->insertInvitedReviewer($database);
            $this->insertReviewerAssignment($database, self::STAFF_REVIEWER_UID, false, 'active');

            $request = $this->postRequest(['docid' => (string)self::DOCID, 'doaction' => '1'], true);
            $result = $this->dispatch(PaperController::class, 'abandonpublicationprocess', $request);
        } finally {
            $database->rollBack();
        }

        self::assertSame('true', $result->body());
        $cancelled = array_map(
            static fn(array $row): array => [(int)$row[1]['UID'], (int)$row[1]['TMP_USER'], $row[1]['STATUS']],
            $this->insertsInto(T_ASSIGNMENTS)
        );
        self::assertSame([[$invitedUid, 1, 'cancelled']], $cancelled, 'only the invited reviewer is removed');
        self::assertSame([], $this->db->deletes(), 'the reports are kept');
    }

    /**
     * @return int id of a reviewer without account, who did not answer the invitation yet
     */
    private function insertInvitedReviewer(Zend_Db_Adapter_Abstract $database): int
    {
        $database->insert(T_TMP_USER, ['EMAIL' => 'reviewer@example.org', 'FIRSTNAME' => 'Ada', 'LASTNAME' => 'Lovelace', 'LANG' => 'en']);
        $uid = (int)$database->lastInsertId();
        $assignmentId = $this->insertReviewerAssignment($database, $uid, true, 'pending');

        $database->insert(T_USER_INVITATIONS, [
            'AID' => $assignmentId,
            'STATUS' => 'pending',
            'SENDER_UID' => 1,
            'SENDING_DATE' => '2026-01-01 00:00:00',
            'EXPIRATION_DATE' => '2099-01-01 00:00:00',
        ]);
        $database->update(T_ASSIGNMENTS, ['INVITATION_ID' => (int)$database->lastInsertId()], ['ID = ?' => $assignmentId]);

        return $uid;
    }

    private function insertReviewerAssignment(Zend_Db_Adapter_Abstract $database, int $uid, bool $isTmpUser, string $status): int
    {
        $database->insert(T_ASSIGNMENTS, [
            'RVID' => RVID,
            'ITEMID' => self::DOCID,
            'ITEM' => 'paper',
            'UID' => $uid,
            'TMP_USER' => (int)$isTmpUser,
            'ROLEID' => Episciences_Acl::ROLE_REVIEWER,
            'STATUS' => $status,
            'WHEN' => '2026-01-01 00:00:00',
        ]);

        return (int)$database->lastInsertId();
    }

    public function testAbandonRollsBackACancellationThatFails(): void
    {
        $this->givenPaper(record: self::RECORD_WITH_AUTHOR);
        $this->givenPendingReviewerInvitation(self::DOCID);
        $this->givenDefaultRoute();
        // Fails once the invitation and the assignment are inserted, before the assignment refers to the invitation
        Episciences_User_AssignmentsManager::setCachePool(new class extends ArrayAdapter {
            #[\Override]
            public function clear(string $prefix = ''): bool
            {
                throw new RuntimeException('Cancellation failure');
            }
        });

        $request = $this->postRequest(['docid' => (string)self::DOCID, 'doaction' => '1'], true);

        try {
            $this->dispatch(PaperController::class, 'abandonpublicationprocess', $request);
            self::fail('The failure must not be hidden');
        } catch (RuntimeException $e) {
            self::assertSame('Cancellation failure', $e->getMessage());
        } finally {
            Episciences_User_AssignmentsManager::setCachePool(new ArrayAdapter());
        }

        self::assertSame(['begin', 'rollback'], $this->db->transactions());
        self::assertSame([], $this->db->updates(), 'the paper is not abandoned');
    }

    /**
     * The mail to the reviewer links to the page of the paper
     */
    private function givenDefaultRoute(): void
    {
        $router = Zend_Controller_Front::getInstance()->getRouter();
        if (!$router->hasRoute('default')) {
            $router->addDefaultRoutes();
        }
    }

    // ------------------------------------------------------------------
    // continuepublicationprocessAction
    // ------------------------------------------------------------------

    public function testContinueRejectsPostWithoutToken(): void
    {
        $this->givenPaper(Episciences_Paper::STATUS_ABANDONED);
        $this->requestToken();

        $request = $this->postRequest([
            'docid' => (string)self::DOCID,
            'doaction' => '1',
        ], false);

        $result = $this->dispatch(PaperController::class, 'continuepublicationprocess', $request);

        self::assertSame(403, $result->statusCode());
        $payload = $result->json();
        self::assertSame(['error' => Episciences_Csrf_Helper::EXPIRED_REQUEST_TOKEN_MESSAGE], $payload);
        self::assertSame('application/json', $result->header('Content-Type'));
        $this->assertCsrfFailureLogged();
        $this->assertNothingWritten();
    }

    public function testContinueRejectsPostWithInvalidToken(): void
    {
        $this->givenPaper(Episciences_Paper::STATUS_ABANDONED);
        $this->requestToken();

        $request = $this->postRequest([
            'docid' => (string)self::DOCID,
            'doaction' => '1',
            'csrf_token' => 'invalid-token',
        ], false);

        $result = $this->dispatch(PaperController::class, 'continuepublicationprocess', $request);

        self::assertSame(403, $result->statusCode());
        $payload = $result->json();
        self::assertSame(['error' => Episciences_Csrf_Helper::EXPIRED_REQUEST_TOKEN_MESSAGE], $payload);
        self::assertSame('application/json', $result->header('Content-Type'));
        $this->assertCsrfFailureLogged();
        $this->assertNothingWritten();
    }

    public function testContinueGetRendersConfirmationModalData(): void
    {
        $this->givenPaper(Episciences_Paper::STATUS_ABANDONED);

        $request = $this->getRequest(['docid' => (string)self::DOCID]);
        $request->setControllerName('paper');
        $result = $this->dispatch(PaperController::class, 'continuepublicationprocess', $request);

        self::assertSame(200, $result->statusCode());
        $view = $result->view;
        self::assertNotNull($view);
        self::assertSame(self::DOCID, $view->docid);
        self::assertNotEmpty($view->message);
        $this->assertNothingWritten();
    }
}
