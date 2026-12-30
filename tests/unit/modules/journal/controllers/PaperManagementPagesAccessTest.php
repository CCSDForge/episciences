<?php

declare(strict_types=1);

namespace unit\modules\journal\controllers;

use ActivityController;
use AdministratepaperController;
use Episciences\Security\AccessLog;
use Episciences_Acl;
use Episciences_Paper;
use PHPUnit\Framework\Attributes\DataProvider;
use unit\library\Episciences\Security\SecurityLogCaptureTrait;
use unit\modules\ControllerTestCase;

require_once dirname(__DIR__, 3) . '/library/Episciences/Security/SecurityLogCaptureTrait.php';

/**
 * The paper pages of the editorial staff (paper management, paper timeline) refuse access through
 * the guards of Episciences_Paper_AccessControlControllerTrait.
 */
final class PaperManagementPagesAccessTest extends ControllerTestCase
{
    use SecurityLogCaptureTrait;

    private const DOCID = 12;
    private const AUTHOR_UID = 99;

    public static function setUpBeforeClass(): void
    {
        self::loadController('journal', 'ActivityController');
        self::loadController('journal', 'AdministratepaperController');
    }

    /**
     * @return iterable<string, array{class-string<\Zend_Controller_Action>}>
     */
    public static function paperManagementPages(): iterable
    {
        yield 'administratepaper/view' => [AdministratepaperController::class];
        yield 'activity/view' => [ActivityController::class];
    }

    protected function setUp(): void
    {
        $this->givenJournal();
    }

    /**
     * @dataProvider paperManagementPages
     * @param class-string<\Zend_Controller_Action> $controller
     */
    public function testAuthorIsSentBackToTheirSubmission(string $controller): void
    {
        $this->givenPaper(Episciences_Paper::STATUS_SUBMITTED);
        $this->logInAs([Episciences_Acl::ROLE_EDITOR, Episciences_Acl::ROLE_AUTHOR], self::AUTHOR_UID);

        $result = $this->dispatch($controller, 'view', $this->getRequest([], ['id' => self::DOCID]));

        self::assertSame('/paper/view?id=' . self::DOCID, $result->redirectUrl());
    }

    /**
     * @return iterable<string, array{class-string<\Zend_Controller_Action>, string}>
     */
    public static function pagesAndStaffRoles(): iterable
    {
        foreach (self::paperManagementPages() as $page => [$controller]) {
            foreach ([Episciences_Acl::ROLE_SECRETARY, Episciences_Acl::ROLE_CHIEF_EDITOR, Episciences_Acl::ROLE_EDITOR] as $role) {
                yield "$page, $role" => [$controller, $role];
            }
        }
    }

    /**
     * @param class-string<\Zend_Controller_Action> $controller
     */
    #[DataProvider('pagesAndStaffRoles')]
    public function testCoAuthorWithAnEditorialRoleIsSentToThePaperPage(string $controller, string $role): void
    {
        $this->givenPaper(Episciences_Paper::STATUS_SUBMITTED);
        // Of this version or of another one: the rule is the same
        $this->coAuthoredDocIds = [self::DOCID];
        $this->logInAs([$role]);

        $result = $this->dispatch($controller, 'view', $this->getRequest([], ['id' => self::DOCID]));

        self::assertSame('/paper/view?id=' . self::DOCID, $result->redirectUrl());
        self::assertContains([AccessLog::ACCESS_REDIRECTED, 'co_author'], $this->loggedEvents());
    }

    /**
     * @dataProvider paperManagementPages
     * @param class-string<\Zend_Controller_Action> $controller
     */
    public function testGuestEditorOfAnotherPaperIsSentBackToTheirPapers(string $controller): void
    {
        $this->givenPaper(Episciences_Paper::STATUS_SUBMITTED);
        $this->logInAs([Episciences_Acl::ROLE_GUEST_EDITOR]);

        $result = $this->dispatch($controller, 'view', $this->getRequest([], ['id' => self::DOCID]));

        self::assertStringContainsString('/administratepaper/assigned', (string)$result->redirectUrl());
        // the paper was found: the redirection comes from the permissions guard, not from the "paper not found" one
        self::assertContains([AccessLog::ACCESS_REDIRECTED, 'paper_permissions'], $this->loggedEvents());
    }

    /**
     * The permissions are checked on every version, an obsolete one included.
     */
    public function testGuestEditorOfAnotherPaperIsSentBackFromAnObsoleteVersion(): void
    {
        $this->givenPaper(Episciences_Paper::STATUS_OBSOLETE);
        $this->logInAs([Episciences_Acl::ROLE_GUEST_EDITOR]);

        $result = $this->dispatch(AdministratepaperController::class, 'view', $this->getRequest([], ['id' => self::DOCID]));

        self::assertStringContainsString('/administratepaper/assigned', (string)$result->redirectUrl());
        self::assertContains([AccessLog::ACCESS_REDIRECTED, 'paper_permissions'], $this->loggedEvents());
    }

    private function givenPaper(int $status): void
    {
        $this->db->respondTo('/FROM `PAPERS`/', [[
            'DOCID' => self::DOCID,
            'PAPERID' => self::DOCID,
            'RVID' => RVID,
            'VID' => 0,
            'SID' => 0,
            'UID' => self::AUTHOR_UID,
            'STATUS' => $status,
            'VERSION' => 1,
            'IDENTIFIER' => '1234',
            'REPOID' => 1,
            'FLAG' => 'submitted',
            'WHEN' => '2026-01-01 00:00:00',
            'SUBMISSION_DATE' => '2026-01-01 00:00:00',
            'MODIFICATION_DATE' => '2026-01-01 00:00:00',
        ]]);
    }
}
