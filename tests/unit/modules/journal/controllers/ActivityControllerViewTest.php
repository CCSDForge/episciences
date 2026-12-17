<?php

declare(strict_types=1);

namespace unit\modules\journal\controllers;

use ActivityController;
use Episciences\Security\AccessLog;
use Episciences_Acl;
use Episciences_Paper;
use PHPUnit\Framework\Attributes\DataProvider;
use unit\library\Episciences\Security\SecurityLogCaptureTrait;
use unit\modules\ControllerTestCase;

require_once dirname(__DIR__, 3) . '/library/Episciences/Security/SecurityLogCaptureTrait.php';

/**
 * Paper timeline page (activity/view)
 */
final class ActivityControllerViewTest extends ControllerTestCase
{
    use SecurityLogCaptureTrait;

    private const int DOCID = 12;
    private const int LATEST_DOCID = 13;
    private const int OTHER_RVID = RVID + 1000;
    private const string PAPERS_LIST_URL = '/administratepaper/list';

    private int $paperStatus = Episciences_Paper::STATUS_SUBMITTED;

    private int $paperRvid = RVID;

    public static function setUpBeforeClass(): void
    {
        self::loadController('journal', 'ActivityController');
    }

    protected function setUp(): void
    {
        $this->givenJournal();
        $this->db->respondTo('/FROM `PAPERS`/', function (string $sql): array {
            if (str_contains($sql, '`DOCID` FROM')) {
                return [['DOCID' => self::LATEST_DOCID]];
            }
            if (!str_contains($sql, 'DOCID = ' . self::DOCID) || !$this->journalFilterMatches($sql)) {
                return [];
            }

            return [$this->paperRow()];
        });
    }

    /**
     * @return iterable<string, array{mixed, bool}> id, and whether it is looked up
     */
    public static function missingPaperIds(): iterable
    {
        yield 'zero' => ['0', false];
        yield 'negative' => ['-' . self::DOCID, false];
        yield 'array' => [[self::DOCID], false];
        yield 'unknown' => ['999', true];
    }

    #[DataProvider('missingPaperIds')]
    public function testMissingPaperSendsBackToThePapersList(mixed $id, bool $isLookedUp): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);

        $result = $this->dispatch(ActivityController::class, 'view', $this->getRequest([], ['id' => $id]));

        self::assertSame(self::PAPERS_LIST_URL, $result->redirectUrl());
        self::assertSame([[AccessLog::NOT_FOUND_MASKED, 'paper_not_in_journal']], $this->loggedEvents());
        self::assertSame($isLookedUp ? 1 : 0, count($this->paperSelects()));
    }

    public function testPaperOfAnotherJournalIsAnsweredAsMissing(): void
    {
        $this->paperRvid = self::OTHER_RVID;
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);

        $result = $this->dispatch(ActivityController::class, 'view', $this->getRequest([], ['id' => (string)self::DOCID]));

        self::assertSame(self::PAPERS_LIST_URL, $result->redirectUrl());
        self::assertSame([[AccessLog::NOT_FOUND_MASKED, 'paper_not_in_journal', self::DOCID]], $this->loggedEvents('reason', 'docid'));
        $paperSelects = $this->paperSelects();
        self::assertCount(1, $paperSelects);
        self::assertStringContainsString('RVID = ' . RVID, $paperSelects[0]);
    }

    public function testObsoleteVersionOpensTheLatestVersionForAllowedUsers(): void
    {
        $this->paperStatus = Episciences_Paper::STATUS_OBSOLETE;
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);

        $result = $this->dispatch(ActivityController::class, 'view', $this->getRequest([], ['id' => (string)self::DOCID]));

        self::assertSame('/activity/view?id=' . self::LATEST_DOCID, $result->redirectUrl());
    }

    public function testObsoleteVersionRequiresThePaperPermissions(): void
    {
        $this->paperStatus = Episciences_Paper::STATUS_OBSOLETE;
        $this->logInAs([Episciences_Acl::ROLE_GUEST_EDITOR]);

        $result = $this->dispatch(ActivityController::class, 'view', $this->getRequest([], ['id' => (string)self::DOCID]));

        self::assertStringContainsString('/administratepaper/assigned', (string)$result->redirectUrl());
        self::assertContains([AccessLog::ACCESS_REDIRECTED, 'paper_permissions'], $this->loggedEvents());
    }

    public function testCurrentVersionIsShownToAllowedUsers(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);

        $result = $this->dispatch(ActivityController::class, 'view', $this->getRequest([], ['id' => (string)self::DOCID]));

        self::assertNull($result->redirectUrl());
        self::assertSame([], $this->loggedEvents());
        self::assertInstanceOf(Episciences_Paper::class, $result->view?->paper);
        self::assertSame(self::DOCID, $result->view->paper->getDocid());
    }

    /**
     * @return list<string>
     */
    private function paperSelects(): array
    {
        return array_values(array_filter($this->db->selects(), static fn(string $sql): bool => str_contains($sql, 'FROM `PAPERS`')));
    }

    /**
     * A query restricted to a journal only finds the papers of that journal
     */
    private function journalFilterMatches(string $sql): bool
    {
        if (preg_match('/RVID = (\d+)/', $sql, $matches) !== 1) {
            return true;
        }

        return (int)$matches[1] === $this->paperRvid;
    }

    /**
     * @return array<string, mixed>
     */
    private function paperRow(): array
    {
        return [
            'DOCID' => self::DOCID,
            'PAPERID' => self::DOCID,
            'RVID' => $this->paperRvid,
            'VID' => 0,
            'SID' => 0,
            'UID' => 99,
            'STATUS' => $this->paperStatus,
            'VERSION' => 1,
            'IDENTIFIER' => '1234',
            'REPOID' => 1,
            'FLAG' => 'submitted',
            'WHEN' => '2026-01-01 00:00:00',
            'SUBMISSION_DATE' => '2026-01-01 00:00:00',
            'MODIFICATION_DATE' => '2026-01-01 00:00:00',
        ];
    }
}
