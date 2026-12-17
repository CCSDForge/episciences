<?php

declare(strict_types=1);

namespace unit\modules\journal\controllers;

use AdministratepaperController;
use Episciences\Security\AccessLog;
use Episciences_Acl;
use Episciences_Paper;
use Episciences_User_Assignment;
use Episciences_User_AssignmentsManager;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use unit\library\Episciences\Security\SecurityLogCaptureTrait;
use unit\modules\ControllerTestCase;
use unit\modules\support\DispatchResult;

require_once dirname(__DIR__, 3) . '/library/Episciences/Security/SecurityLogCaptureTrait.php';

/**
 * Co-author removed from the paper management page (ajaxrequestremovecoauthor): the administrators remove
 * a co-author of a paper of the current journal they may manage.
 */
final class AdministratepaperCoAuthorRemovalTest extends ControllerTestCase
{
    use SecurityLogCaptureTrait;

    private const int DOCID = 12;
    private const int AID = 31;
    private const int CO_AUTHOR_UID = 77;
    private const int SUBMITTER_UID = 99;

    /** @var array<string, mixed>|null row of the assignment found, null when there is none */
    private ?array $assignment = null;

    private int $paperRvid = RVID;

    #[\Override]
    public static function setUpBeforeClass(): void
    {
        self::loadController('journal', 'AdministratepaperController');
    }

    #[\Override]
    protected function setUp(): void
    {
        Episciences_User_AssignmentsManager::setCachePool(new ArrayAdapter(0, false));
        $this->givenJournal();
        $this->assignment = [
            'ID' => self::AID,
            'RVID' => RVID,
            'ITEM' => Episciences_User_Assignment::ITEM_PAPER,
            'ITEMID' => self::DOCID,
            'UID' => self::CO_AUTHOR_UID,
            'TMP_USER' => 0,
            'ROLEID' => Episciences_Acl::ROLE_CO_AUTHOR,
            'STATUS' => Episciences_User_Assignment::STATUS_ACTIVE,
            'WHEN' => '2026-01-01 00:00:00',
        ];
        $this->db->respondTo('/FROM `' . preg_quote(T_ASSIGNMENTS, '/') . '`/', fn(string $sql): array => $this->assignmentRows($sql));
        // A paper of another journal is not found in the current journal
        $this->db->respondTo('/FROM `PAPERS`/', fn(string $sql): array => $this->paperRvid !== RVID && preg_match("/RVID = '?" . RVID . "\\b/", $sql) === 1 ? [] : [[
            'DOCID' => self::DOCID,
            'PAPERID' => self::DOCID,
            'RVID' => $this->paperRvid,
            'VID' => 0,
            'SID' => 0,
            'UID' => self::SUBMITTER_UID,
            'STATUS' => Episciences_Paper::STATUS_SUBMITTED,
            'VERSION' => 1,
            'IDENTIFIER' => '0123.45678',
            'REPOID' => 2,
            'FLAG' => 'submitted',
            'WHEN' => '2026-01-01 00:00:00',
            'SUBMISSION_DATE' => '2026-01-01 00:00:00',
            'MODIFICATION_DATE' => '2026-01-01 00:00:00',
        ]]);
        $this->logInAs([Episciences_Acl::ROLE_ADMIN]);
    }

    #[\Override]
    protected function tearDown(): void
    {
        Episciences_User_AssignmentsManager::setCachePool(new ArrayAdapter(0, false));
    }

    /**
     * Assignments of the paper: the editors are read when the permissions are checked, the paper has none
     *
     * @return list<array<string, mixed>>
     */
    private function assignmentRows(string $sql): array
    {
        if (!str_contains($sql, "ROLEID = '" . Episciences_Acl::ROLE_CO_AUTHOR . "'")) {
            return [];
        }

        return $this->assignment === null ? [] : [$this->assignment];
    }

    /**
     * @param array<string, mixed> $post
     */
    private function removeCoAuthor(array $post = [], bool $withRequestToken = true): DispatchResult
    {
        return $this->dispatch(
            AdministratepaperController::class,
            'ajaxrequestremovecoauthor',
            $this->xhrPostRequest($post + ['docId' => (string)self::DOCID, 'uid' => (string)self::CO_AUTHOR_UID, 'rvid' => (string)RVID], $withRequestToken)
        );
    }

    /**
     * @return array<string, mixed> flash messages, by namespace
     */
    private static function flashMessages(): array
    {
        $messages = $_SESSION['FlashMessenger'] ?? [];

        return is_array($messages) ? array_filter($messages) : [];
    }

    private function assertRefusedWith(DispatchResult $result, int $httpCode): void
    {
        self::assertSame($httpCode, $result->statusCode());
        self::assertSame('', $result->output);
        self::assertNull($result->redirectUrl());
        self::assertSame([], self::flashMessages());
        self::assertSame([], $this->db->deletes());
    }

    public function testAdministratorRemovesACoAuthorOfThePaper(): void
    {
        $result = $this->removeCoAuthor();

        self::assertSame(200, $result->statusCode());
        self::assertSame('1', $result->output);
        $deletes = $this->db->deletes();
        self::assertCount(1, $deletes);
        self::assertSame(T_ASSIGNMENTS, $deletes[0]['table']);
        self::assertSame(['ID = ?' => self::AID], $deletes[0]['where']);
        self::assertArrayHasKey('success', self::flashMessages());
    }

    public function testCoAuthorRemovalRequiresTheRequestToken(): void
    {
        $result = $this->removeCoAuthor([], false);

        $this->assertRefusedWith($result, 403);
    }

    public function testCoAuthorsAreRemovedByTheAdministratorsOnly(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_EDITOR]);

        $result = $this->removeCoAuthor();

        $this->assertRefusedWith($result, 403);
    }

    public function testCoAuthorOfAPaperOfAnotherJournalIsAnsweredAsUnknown(): void
    {
        $this->paperRvid = RVID + 1;

        $result = $this->removeCoAuthor();

        $this->assertRefusedWith($result, 404);
        self::assertSame([[AccessLog::NOT_FOUND_MASKED, 'paper_not_in_journal']], $this->loggedEvents());
    }

    public function testCoAuthorOfAnOwnSubmissionIsKept(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_ADMIN], self::SUBMITTER_UID);

        $result = $this->removeCoAuthor();

        $this->assertRefusedWith($result, 403);
        self::assertSame([[AccessLog::HTTP_FORBIDDEN, 'own_submission']], $this->loggedEvents());
    }

    /**
     * @return iterable<string, array{array<string, mixed>|null, mixed}>
     */
    public static function assignmentsOtherThanACoAuthorOfThePaper(): iterable
    {
        yield 'no assignment' => [null, (string)self::CO_AUTHOR_UID];
        yield 'reviewer' => [['ROLEID' => Episciences_User_Assignment::ROLE_REVIEWER], (string)self::CO_AUTHOR_UID];
        yield 'co-author of another paper' => [['ITEMID' => self::DOCID + 1], (string)self::CO_AUTHOR_UID];
        yield 'co-author of a volume' => [['ITEM' => Episciences_User_Assignment::ITEM_VOLUME], (string)self::CO_AUTHOR_UID];
        yield 'co-author in another journal' => [['RVID' => RVID + 1], (string)self::CO_AUTHOR_UID];
        yield 'list of uids' => [[], [(string)self::CO_AUTHOR_UID]];
        yield 'zero' => [[], '0'];
    }

    /**
     * @param array<string, mixed>|null $assignment changes to the co-author assignment, null when there is none
     */
    #[DataProvider('assignmentsOtherThanACoAuthorOfThePaper')]
    public function testOnlyACoAuthorOfThePaperIsRemoved(?array $assignment, mixed $uid): void
    {
        $this->assignment = $assignment === null ? null : array_merge((array)$this->assignment, $assignment);

        $result = $this->removeCoAuthor(['uid' => $uid]);

        $this->assertRefusedWith($result, 404);
        self::assertSame([[AccessLog::NOT_FOUND_MASKED, 'co_author_not_of_paper']], $this->loggedEvents());
    }
}
