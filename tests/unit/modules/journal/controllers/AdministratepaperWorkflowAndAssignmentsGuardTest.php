<?php

declare(strict_types=1);

namespace unit\modules\journal\controllers;

use AdministratepaperController;
use Episciences_Acl;
use Episciences_Csrf_Helper;
use Episciences_PapersManager;
use Episciences_User;
use unit\library\Episciences\Security\SecurityLogCaptureTrait;
use unit\modules\ControllerTestCase;
use Zend_Controller_Action_Helper_FlashMessenger;
use Zend_Controller_Front;

/**
 * Behavioral tests for POST + CSRF and paper-scope checks on:
 * - AdministratepaperController::saveeditorsAction
 * - AdministratepaperController::savecopyeditorsAction
 * - AdministratepaperController::checkAction (copy-editing & author-validation transitions)
 * - Form token rendering on workflow transition forms
 */
final class AdministratepaperWorkflowAndAssignmentsGuardTest extends ControllerTestCase
{
    use SecurityLogCaptureTrait;

    private const DOCID = 64;
    private const PAPER_OWNER_UID = 999;

    public static function setUpBeforeClass(): void
    {
        self::loadController('journal', 'AdministratepaperController');
    }

    protected function setUp(): void
    {
        Zend_Controller_Front::getInstance()->getRouter()->addDefaultRoutes();
        $this->givenJournal();
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $this->clearFlashMessages();
    }

    protected function tearDown(): void
    {
        $this->clearFlashMessages();
    }

    private function clearFlashMessages(): void
    {
        foreach (['warning', 'success', 'danger'] as $namespace) {
            (new Zend_Controller_Action_Helper_FlashMessenger())->setNamespace($namespace)->clearCurrentMessages();
        }
    }

    /**
     * The paper is only found by the queries that are not restricted to another journal than its own
     */
    private function givenPaper(int $ownerUid = self::PAPER_OWNER_UID, int $rvid = RVID): void
    {
        $row = [
            'DOCID' => self::DOCID,
            'PAPERID' => self::DOCID,
            'RVID' => $rvid,
            'VID' => 0,
            'SID' => 0,
            'UID' => $ownerUid,
            'STATUS' => 0,
            'VERSION' => 1,
            'IDENTIFIER' => '1234',
            'REPOID' => 1,
            'FLAG' => 'submitted',
            'WHEN' => '2026-01-01 00:00:00',
            'SUBMISSION_DATE' => '2026-01-01 00:00:00',
            'MODIFICATION_DATE' => '2026-01-01 00:00:00',
            'PUBLICATION_DATE' => null,
        ];
        $this->db->respondTo('/FROM `PAPERS`/', static function (string $sql) use ($row, $rvid): array {
            $scopedRvid = preg_match('/\bRVID = (\d+)/', $sql, $matches) === 1 ? (int)$matches[1] : null;

            return $scopedRvid === null || $scopedRvid === $rvid ? [$row] : [];
        });
    }

    private function assertNothingWritten(): void
    {
        self::assertSame([], $this->db->inserts());
        self::assertSame([], $this->db->updates());
        self::assertSame([], $this->db->deletes());
    }

    // ------------------------------------------------------------------
    // saveeditorsAction
    // ------------------------------------------------------------------

    public function testSaveEditorsRejectsGetRequest(): void
    {
        $request = $this->getRequest(['docid' => (string)self::DOCID]);

        $result = $this->dispatch(AdministratepaperController::class, 'saveeditors', $request);

        self::assertSame(403, $result->statusCode());
        self::assertSame(['result' => false, 'message' => 'Invalid request'], $result->json());
        $this->assertNothingWritten();
    }

    public function testSaveEditorsRejectsPostWithoutTokenAndAsksToReload(): void
    {
        $this->requestToken();
        $request = $this->postRequest([
            'docid' => (string)self::DOCID,
            'type' => 'editors',
            'editors' => ['12'],
        ], false);

        $result = $this->dispatch(AdministratepaperController::class, 'saveeditors', $request);

        self::assertSame(403, $result->statusCode());
        self::assertSame('application/json', $result->header('Content-Type'));
        self::assertSame(
            ['result' => false, 'message' => Episciences_Csrf_Helper::EXPIRED_REQUEST_TOKEN_MESSAGE],
            $result->json()
        );
        self::assertSame([['csrf_failed', 'missing']], $this->loggedEvents());
        $this->assertNothingWritten();
    }

    public function testSaveEditorsRejectsPostWithInvalidToken(): void
    {
        $this->requestToken();
        $request = $this->postRequest([
            'docid' => (string)self::DOCID,
            'type' => 'editors',
            'editors' => ['12'],
            'csrf_token' => 'invalid-token',
        ], false);

        $result = $this->dispatch(AdministratepaperController::class, 'saveeditors', $request);

        self::assertSame(403, $result->statusCode());
        self::assertSame([['csrf_failed', 'mismatch']], $this->loggedEvents());
        $this->assertNothingWritten();
    }

    public function testSaveEditorsAnswersNotFoundForUnknownPaper(): void
    {
        $request = $this->postRequest([
            'docid' => (string)self::DOCID,
            'type' => 'editors',
            'editors' => ['12'],
        ], true);

        $result = $this->dispatch(AdministratepaperController::class, 'saveeditors', $request);

        self::assertSame(404, $result->statusCode());
        self::assertSame(['result' => false, 'message' => 'Le document demandé n’existe pas.'], $result->json());
        self::assertSame([['not_found_masked', 'paper_not_in_journal', self::DOCID]], $this->loggedEvents('reason', 'docid'));
        $this->assertNothingWritten();
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function assignmentSaves(): iterable
    {
        yield 'saveeditors' => ['saveeditors', 'editors'];
        yield 'savecopyeditors' => ['savecopyeditors', 'copyeditors'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('assignmentSaves')]
    public function testAssignmentOfAPaperOfAnotherJournalIsAnsweredAsAnUnknownPaper(string $action, string $type): void
    {
        $this->givenPaper(self::PAPER_OWNER_UID, 9999);

        $request = $this->postRequest(['docid' => (string)self::DOCID, 'type' => $type, $type => ['12']], true);
        $result = $this->dispatch(AdministratepaperController::class, $action, $request);

        self::assertSame(404, $result->statusCode());
        self::assertSame(['result' => false, 'message' => 'Le document demandé n’existe pas.'], $result->json());
        self::assertSame([['not_found_masked', 'paper_not_in_journal', self::DOCID]], $this->loggedEvents('reason', 'docid'));
        $this->assertNothingWritten();
    }

    public function testSaveEditorsRejectsOwnSubmissionEvenWithSecretaryRole(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY], self::PAPER_OWNER_UID);
        $this->givenPaper(self::PAPER_OWNER_UID);

        $request = $this->postRequest([
            'docid' => (string)self::DOCID,
            'type' => 'editors',
            'editors' => ['12'],
        ], true);

        $result = $this->dispatch(AdministratepaperController::class, 'saveeditors', $request);

        self::assertSame(403, $result->statusCode());
        self::assertSame(
            ['result' => false, 'message' => 'Vous ne pouvez pas modifier un article que vous avez vous-même déposé.'],
            $result->json()
        );
        self::assertSame([['http_forbidden', 'own_submission', self::DOCID]], $this->loggedEvents('reason', 'docid'));
        $this->assertNothingWritten();
    }

    public function testSaveEditorsAcceptsValidRequestOfSecretary(): void
    {
        $this->givenPaper();

        $request = $this->postRequest([
            'docid' => (string)self::DOCID,
            'type' => 'editors',
            'editors' => [],
        ], true);

        $result = $this->dispatch(AdministratepaperController::class, 'saveeditors', $request);

        self::assertSame(200, $result->statusCode());
        self::assertSame(['result' => true], $result->json());
        self::assertSame([], $this->loggedEvents());
    }

    // ------------------------------------------------------------------
    // savecopyeditorsAction
    // ------------------------------------------------------------------

    public function testSaveCopyEditorsRejectsGetRequest(): void
    {
        $request = $this->getRequest(['docid' => (string)self::DOCID]);

        $result = $this->dispatch(AdministratepaperController::class, 'savecopyeditors', $request);

        self::assertSame(403, $result->statusCode());
        $this->assertNothingWritten();
    }

    public function testSaveCopyEditorsRejectsPostWithoutToken(): void
    {
        $this->requestToken();
        $request = $this->postRequest([
            'docid' => (string)self::DOCID,
            'type' => 'copyeditors',
            'copyeditors' => ['12'],
        ], false);

        $result = $this->dispatch(AdministratepaperController::class, 'savecopyeditors', $request);

        self::assertSame(403, $result->statusCode());
        self::assertSame(
            ['result' => false, 'message' => Episciences_Csrf_Helper::EXPIRED_REQUEST_TOKEN_MESSAGE],
            $result->json()
        );
        self::assertSame([['csrf_failed', 'missing']], $this->loggedEvents());
        $this->assertNothingWritten();
    }

    public function testSaveCopyEditorsRejectsPostWithInvalidToken(): void
    {
        $this->requestToken();
        $request = $this->postRequest([
            'docid' => (string)self::DOCID,
            'type' => 'copyeditors',
            'copyeditors' => ['12'],
            'csrf_token' => 'invalid-token',
        ], false);

        $result = $this->dispatch(AdministratepaperController::class, 'savecopyeditors', $request);

        self::assertSame(403, $result->statusCode());
        self::assertSame([['csrf_failed', 'mismatch']], $this->loggedEvents());
        $this->assertNothingWritten();
    }

    public function testSaveCopyEditorsRejectsUnassignedGuestEditor(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_GUEST_EDITOR]);
        $this->givenPaper();

        $request = $this->postRequest([
            'docid' => (string)self::DOCID,
            'type' => 'copyeditors',
            'copyeditors' => ['12'],
        ], true);

        $result = $this->dispatch(AdministratepaperController::class, 'savecopyeditors', $request);

        self::assertSame(403, $result->statusCode());
        self::assertSame(
            ['result' => false, 'message' => "Vous n'avez pas les droits suffisants pour modifier cet article"],
            $result->json()
        );
        self::assertSame([['http_forbidden', 'paper_permissions', self::DOCID]], $this->loggedEvents('reason', 'docid'));
        $this->assertNothingWritten();
    }

    // ------------------------------------------------------------------
    // checkAction (waitingforauthorsources, copyeditingacceptfinalversion, approvedwaitingforfinalpublication)
    // ------------------------------------------------------------------

    public function testCheckActionRedirectsGetRequestWithoutQueryingPaper(): void
    {
        $request = $this->getRequest([], ['id' => (string)self::DOCID]);

        $result = $this->dispatch(AdministratepaperController::class, 'waitingforauthorsources', $request);

        self::assertSame(302, $result->statusCode());
        self::assertSame([], $this->db->selects());
        $this->assertNothingWritten();
    }

    public function testCheckActionRejectsPostWithoutTokenAndSaysNothingWasSent(): void
    {
        $this->requestToken();
        $request = $this->postRequest([
            'authorSourcesRequestSubject' => 'Subject',
            'authorSourcesRequestMessage' => 'Body',
        ], false, ['id' => (string)self::DOCID]);

        $result = $this->dispatch(AdministratepaperController::class, 'waitingforauthorsources', $request);

        self::assertSame(302, $result->statusCode());
        self::assertSame(
            ["Votre session a expiré ou la page est restée ouverte trop longtemps : par sécurité, votre demande n'a pas été enregistrée et aucun courriel n'a été envoyé. Merci de recommencer."],
            $this->errorMessages()
        );
        self::assertSame([['csrf_failed', 'missing']], $this->loggedEvents());
        $this->assertNothingWritten();
    }

    public function testCheckActionRejectsPostWithInvalidToken(): void
    {
        $this->requestToken();
        $request = $this->postRequest([
            'ceAcceptFinalVersionRequestSubject' => 'Subject',
            'ceAcceptFinalVersionRequestMessage' => 'Body',
            'csrf_token' => 'invalid-token',
        ], false, ['id' => (string)self::DOCID]);

        $result = $this->dispatch(AdministratepaperController::class, 'copyeditingacceptfinalversion', $request);

        self::assertSame(302, $result->statusCode());
        self::assertCount(1, $this->errorMessages());
        self::assertSame([['csrf_failed', 'mismatch']], $this->loggedEvents());
        $this->assertNothingWritten();
    }

    public function testCheckActionRejectsUnassignedGuestEditorWithValidToken(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_GUEST_EDITOR]);
        $this->givenPaper();

        $request = $this->postRequest([], true, ['id' => (string)self::DOCID]);

        $result = $this->dispatch(AdministratepaperController::class, 'reviewformattingdeposed', $request);

        self::assertSame(302, $result->statusCode());
        self::assertSame(
            ["Vous n'avez pas les droits suffisants pour modifier cet article"],
            $this->errorMessages()
        );
        self::assertSame(
            [['access_redirected', 'paper_permissions', self::DOCID]],
            $this->loggedEvents('reason', 'docid')
        );
        $this->assertNothingWritten();
    }

    public function testCheckActionExplainsRefusalOfOwnSubmission(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY], self::PAPER_OWNER_UID);
        $this->givenPaper(self::PAPER_OWNER_UID);

        $request = $this->postRequest([], true, ['id' => (string)self::DOCID]);

        $result = $this->dispatch(AdministratepaperController::class, 'waitingforauthorsources', $request);

        self::assertSame(302, $result->statusCode());
        self::assertSame(
            ['Vous ne pouvez pas modifier un article que vous avez vous-même déposé.'],
            $this->errorMessages()
        );
        self::assertSame(
            [['access_redirected', 'own_submission', self::DOCID]],
            $this->loggedEvents('reason', 'docid')
        );
        $this->assertNothingWritten();
    }

    /**
     * @return list<string>
     */
    private function errorMessages(): array
    {
        return (new Zend_Controller_Action_Helper_FlashMessenger())->setNamespace('danger')->getCurrentMessages();
    }

    // ------------------------------------------------------------------
    // Form token elements
    // ------------------------------------------------------------------

    public function testApprovedFormContainsSessionTokenElement(): void
    {
        $form = Episciences_PapersManager::getApprovedForm(self::DOCID);
        $tokenElement = $form->getElement('csrf_token');

        self::assertNotNull($tokenElement);
        self::assertSame($this->requestToken(), $tokenElement->getValue());
    }

    public function testWaitingForAuthorSourcesFormContainsSessionTokenElement(): void
    {
        $author = new Episciences_User(['UID' => self::PAPER_OWNER_UID, 'SCREEN_NAME' => 'Author Name', 'EMAIL' => 'author@example.org']);

        $form = Episciences_PapersManager::getWaitingForAuthorSourcesForm([
            'id' => self::DOCID,
            'author' => $author,
            'subject' => 'Subject',
            'body' => 'Body',
        ]);
        $tokenElement = $form->getElement('csrf_token');

        self::assertNotNull($tokenElement);
        self::assertSame($this->requestToken(), $tokenElement->getValue());
    }
}
