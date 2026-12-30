<?php

declare(strict_types=1);

namespace unit\modules\journal\controllers;

use Episciences\Security\AccessLog;
use Episciences_Paper;
use Episciences_User_AssignmentsManager;
use Episciences_User_Invitation;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use ReviewerController;
use unit\library\Episciences\Security\SecurityLogCaptureTrait;
use unit\modules\ControllerTestCase;
use unit\modules\support\DispatchResult;
use Zend_Controller_Action_HelperBroker;
use Zend_Controller_Request_HttpTestCase;
use Zend_Controller_Response_HttpTestCase;

/**
 * Invitation page of a reviewer that cannot be shown: no assignment, another journal, no paper, malformed id.
 *
 * The invitations are legacy invitations of an account (no link token): their id gives access, so the tests
 * reach the lookups of the invitation, of its assignment and of its paper.
 */
final class ReviewerControllerInvitationActionTest extends ControllerTestCase
{
    use SecurityLogCaptureTrait;

    private const int INVITATION_ID = 7;
    private const int INVITED_UID = 200;
    private const int ASSIGNMENT_ID = 300;
    private const int DOCID = 4159;
    private const string NOT_FOUND = "Cette invitation n'existe pas !";

    public static function setUpBeforeClass(): void
    {
        self::loadController('journal', 'ReviewerController');
    }

    protected function setUp(): void
    {
        // The assignments are cached for the process: drop those of the previous tests
        Episciences_User_AssignmentsManager::getCachePool()->clear();
        // The view is shared by all the controllers of the process: drop the variables set by the previous tests
        Zend_Controller_Action_HelperBroker::getStaticHelper('viewRenderer')->view?->clearVars();
    }

    public function testInvitationWithoutAssignmentIsReportedAsMissing(): void
    {
        $this->givenInvitation();

        $view = $this->openInvitation()->view;

        self::assertSame([self::NOT_FOUND], $view?->errors);
        self::assertNull($view->invitation);
    }

    public function testInvitationOfAnotherJournalIsReportedAsMissingAndLogged(): void
    {
        $this->givenInvitation();
        $this->givenAssignmentOfJournal(RVID + 7);

        $view = $this->openInvitation()->view;

        self::assertSame([self::NOT_FOUND], $view?->errors);
        self::assertNull($view->invitation);
        self::assertNull($view->paper);
        self::assertSame(
            [[AccessLog::NOT_FOUND_MASKED, 'invitation_not_in_journal', self::INVITATION_ID]],
            $this->loggedEvents('reason', 'invitation_id')
        );
    }

    public function testInvitationWhosePaperNoLongerExistsIsReportedAsMissing(): void
    {
        $this->givenInvitation();
        $this->givenAssignmentOfJournal(RVID);

        $view = $this->openInvitation()->view;

        self::assertSame([self::NOT_FOUND], $view?->errors);
        self::assertNull($view->invitation);
        self::assertNull($view->paper);
    }

    public function testPaperOfTheInvitationIsLoadedFromTheCurrentJournal(): void
    {
        $this->givenInvitation();
        $this->givenAssignmentOfJournal(RVID);

        $this->openInvitation();

        $paperQueries = $this->paperQueries();
        self::assertCount(1, $paperQueries);
        self::assertMatchesRegularExpression('/RVID = \'?' . RVID . '\b/', $paperQueries[0]);
    }

    public function testPaperOfTheCoverLetterIsLoadedFromTheCurrentJournal(): void
    {
        $controller = new ReviewerController(new Zend_Controller_Request_HttpTestCase(), new Zend_Controller_Response_HttpTestCase());

        self::assertNull((new ReflectionMethod(ReviewerController::class, 'findInvitedPaper'))->invoke($controller, self::DOCID));

        $paperQueries = $this->paperQueries();
        self::assertCount(1, $paperQueries);
        self::assertMatchesRegularExpression('/RVID = \'?' . RVID . '\b/', $paperQueries[0]);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function malformedInvitationIds(): iterable
    {
        yield 'decimal' => [self::INVITATION_ID . '.0'];
        yield 'exponent' => [self::INVITATION_ID . 'e0'];
        yield 'leading space' => [' ' . self::INVITATION_ID];
        yield 'zero' => ['0'];
    }

    #[DataProvider('malformedInvitationIds')]
    public function testInvitationIdMustBeAPositiveInteger(string $requestedId): void
    {
        $this->givenInvitation();
        $this->givenAssignmentOfJournal(RVID);

        $view = $this->openInvitation($requestedId)->view;

        self::assertSame([self::NOT_FOUND], $view?->errors);
        self::assertNull($view->invitation);
        self::assertSame([], $this->db->selects(), 'nothing is read');
    }

    public function testExpiredInvitationKeepsItsMessageWithoutLoadingThePaper(): void
    {
        $this->givenInvitation('-1 day');
        $this->givenAssignmentOfJournal(RVID);

        $view = $this->openInvitation()->view;

        self::assertSame('Cette invitation a expiré.', $view?->errors);
        self::assertTrue($view->displayInvitationDetails);
        self::assertNull($view->paper);
        self::assertSame([], $this->paperQueries());
    }

    /**
     * Called directly: the action first builds the notice of the paper, which is not done in CLI
     */
    public function testTheFilesOfATemporaryVersionAreLinkedToTheInvitation(): void
    {
        $request = $this->getRequest(params: ['tmp' => 'linkvalue']);
        $controller = new ReviewerController($request, new Zend_Controller_Response_HttpTestCase());
        $paper = new Episciences_Paper();
        $paper->setPaperid(self::DOCID);
        $paper->setRepoid(0);
        $paper->setIdentifier(self::DOCID . '/["main.pdf","answer.pdf"]');

        $urls = (new ReflectionMethod(ReviewerController::class, 'invitedVersionFileUrls'))
            ->invoke($controller, $paper, new Episciences_User_Invitation(['id' => self::INVITATION_ID]));

        self::assertSame(['main.pdf', 'answer.pdf'], array_keys($urls));
        foreach (array_values($urls) as $index => $url) {
            self::assertStringContainsString('/reviewer/invitationfile/file/' . ($index + 1) . '/id/' . self::INVITATION_ID, $url);
            self::assertStringContainsString('/tmp/linkvalue', $url);
        }
    }

    private function openInvitation(?string $requestedId = null): DispatchResult
    {
        $request = $this->getRequest(params: ['id' => $requestedId ?? (string)self::INVITATION_ID]);

        return $this->dispatch(ReviewerController::class, 'invitation', $request);
    }

    /**
     * A pending legacy invitation (no link token) of the assignment, expiring at $expirationDate.
     */
    private function givenInvitation(string $expirationDate = '+1 week'): void
    {
        $this->db->respondTo('/FROM `' . preg_quote(T_USER_INVITATIONS, '/') . '`/', [[
            'ID' => self::INVITATION_ID,
            'AID' => self::ASSIGNMENT_ID,
            'STATUS' => Episciences_User_Invitation::STATUS_PENDING,
            'TOKEN' => null,
            'SENDING_DATE' => date('Y-m-d H:i:s', (int)strtotime('-1 day')),
            'EXPIRATION_DATE' => date('Y-m-d H:i:s', (int)strtotime($expirationDate)),
        ]]);
    }

    /**
     * The assignment of the invitation, in journal $rvId: as the database would, the lookup filtering on another
     * journal does not return it.
     */
    private function givenAssignmentOfJournal(int $rvId): void
    {
        $this->db->respondTo(
            '/FROM `' . preg_quote(T_ASSIGNMENTS, '/') . '`/',
            static fn(string $sql): array => preg_match('/RVID\W*\s*=\s*\'?(\d+)/', $sql, $match) && (int)$match[1] !== $rvId ? [] : [[
                'ID' => self::ASSIGNMENT_ID,
                'RVID' => $rvId,
                'ITEMID' => self::DOCID,
                'ITEM' => 'paper',
                'UID' => self::INVITED_UID,
                'TMP_USER' => 0,
                'ROLEID' => 'reviewer',
                'STATUS' => 'pending',
                'WHEN' => '2026-01-01 00:00:00',
                'DEADLINE' => null,
            ]]
        );
    }

    /**
     * @return list<string> SQL of the paper queries
     */
    private function paperQueries(): array
    {
        return array_values(array_filter(
            $this->db->selects(),
            static fn(string $sql): bool => (bool)preg_match('/FROM `' . preg_quote(T_PAPERS, '/') . '`/', $sql)
        ));
    }
}
