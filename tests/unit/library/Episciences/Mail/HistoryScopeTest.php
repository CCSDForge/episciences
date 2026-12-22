<?php

declare(strict_types=1);

namespace unit\library\Episciences\Mail;

use Episciences\AppRegistry;
use Episciences\Mail\HistoryScope;
use Episciences_Acl;
use Episciences_Editor;
use Episciences_Review;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use stdClass;
use unit\modules\ControllerTestCase;
use Zend_Exception;

/**
 * Documents whose mails the logged user reads in the journal mail history, and whether the mails without
 * document are left out. The logged user holds real roles; the journal settings, the editors and the
 * document ids of the journal are stubbed.
 */
final class HistoryScopeTest extends ControllerTestCase
{
    private const int OTHER_UID = 77;
    private const array JOURNAL_DOCIDS = [10, 11, 12, 13];

    /** @var array<int, Episciences_Editor> */
    private array $editors = [];
    /** @var array<int, list<int>> */
    private array $docIdsNotInConflict = [];

    /**
     * @param array<string, mixed> $settings
     */
    private function journal(array $settings): Episciences_Review
    {
        $journal = $this->createMock(Episciences_Review::class);
        $journal->method('getSetting')->willReturnCallback(static fn(string $name): mixed => $settings[$name] ?? null);
        $journal->method('getRvid')->willReturn(RVID);

        return $journal;
    }

    /**
     * @param list<int> $assignedDocIds
     * @param list<int> $docIdsNotInConflict versions of the papers without declared conflict
     */
    private function givenEditor(int $uid, bool $mayDeclareConflict, array $assignedDocIds = [], array $docIdsNotInConflict = []): void
    {
        $editor = $this->createMock(Episciences_Editor::class);
        $editor->method('isNotAllowedToDeclareConflict')->willReturn(!$mayDeclareConflict);
        $editor->method('getAssignedPapers')->willReturn(array_fill_keys($assignedDocIds, new stdClass()));
        $editor->method('getUid')->willReturn($uid);
        $this->editors[$uid] = $editor;
        $this->docIdsNotInConflict[$uid] = $docIdsNotInConflict;
    }

    /**
     * @param array<string, mixed> $settings
     * @param list<int> $docIdsInConflict
     */
    private function scope(array $settings, array $docIdsInConflict = []): HistoryScope
    {
        $editors = $this->editors;
        $docIdsNotInConflict = $this->docIdsNotInConflict;

        return HistoryScope::fromSources(
            $this->journal($settings),
            static fn(int $uid): Episciences_Editor => $editors[$uid],
            static fn(Episciences_Review $journal): array => self::JOURNAL_DOCIDS,
            static fn(int $uid, string $answer): array => $answer === 'yes' ? $docIdsInConflict : $docIdsNotInConflict[$uid]
        );
    }

    /**
     * @return array<string, mixed>
     */
    private static function withConflictCheck(): array
    {
        return [Episciences_Review::SETTING_SYSTEM_IS_COI_ENABLED => '1'];
    }

    public function testSecretaryReadsTheWholeHistoryWithoutConflictCheck(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $this->givenEditor(self::UID, true);

        $scope = $this->scope([]);

        self::assertSame(self::JOURNAL_DOCIDS, $scope->docIds);
        self::assertFalse($scope->strict);
    }

    public function testEncapsulatedEditorReadsTheMailsOfTheAssignedPapers(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_EDITOR]);
        $this->givenEditor(self::UID, true, [11, 13]);

        $scope = $this->scope([Episciences_Review::SETTING_ENCAPSULATE_EDITORS => '1']);

        self::assertSame([11, 13], $scope->docIds);
        self::assertFalse($scope->strict);
    }

    public function testEditorOfAnOpenJournalReadsTheMailsWithoutDocument(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_EDITOR]);
        $this->givenEditor(self::UID, true, [11, 13]);

        $scope = $this->scope([]);

        self::assertSame([], $scope->docIds);
        self::assertFalse($scope->strict);
    }

    public function testAssignedPapersLookupFailureGivesNoDocument(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_EDITOR]);
        $editor = $this->createMock(Episciences_Editor::class);
        $editor->method('getAssignedPapers')->willThrowException(new Zend_Exception('lookup failed'));
        $this->editors[self::UID] = $editor;

        $handler = new TestHandler();
        // The registry is restored after each test (see ControllerTestCase)
        AppRegistry::set('appLogger', new Logger('test', [$handler]));

        $scope = $this->scope([Episciences_Review::SETTING_ENCAPSULATE_EDITORS => '1']);

        self::assertSame([], $scope->docIds);
        self::assertTrue($handler->hasWarningThatContains('assigned papers lookup failed'));
    }

    public function testEditorReadsTheMailsOfThePapersWithoutDeclaredConflict(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_EDITOR]);
        $this->givenEditor(self::UID, true, [], [10, 11, 13]);

        $scope = $this->scope(self::withConflictCheck());

        self::assertSame([10, 11, 13], $scope->docIds);
        self::assertTrue($scope->strict);
    }

    public function testAdministratorReadsEveryPaperExceptTheirConflicts(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_ADMIN]);
        $this->givenEditor(self::UID, false);

        $scope = $this->scope(self::withConflictCheck(), [11, 12]);

        self::assertSame([10, 13], $scope->docIds);
        self::assertTrue($scope->strict);
    }

    public function testRootReadsTheWholeHistory(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_ROOT]);
        $this->givenEditor(self::UID, false);

        $scope = $this->scope(self::withConflictCheck(), [11]);

        self::assertSame(self::JOURNAL_DOCIDS, $scope->docIds);
        self::assertFalse($scope->strict);
    }

    public function testMemberReadsTheirOwnMailsOnly(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_MEMBER]);
        $this->givenEditor(self::UID, false);

        $scope = $this->scope(self::withConflictCheck());

        self::assertSame([], $scope->docIds);
        self::assertTrue($scope->strict);
    }

    public function testSwitchedUserReadsThePapersWithoutConflictOfTheOriginalUser(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_EDITOR]);
        $this->impersonate([Episciences_Acl::ROLE_EDITOR], self::OTHER_UID);
        $this->givenEditor(self::UID, true, [], [12]);
        $this->givenEditor(self::OTHER_UID, true, [], [10, 11]);

        $scope = $this->scope(self::withConflictCheck());

        self::assertSame([12], $scope->docIds);
        self::assertTrue($scope->strict);
    }

    public function testAdministratorSwitchedToAnEditorReadsThePapersWithoutConflictOfTheEditor(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_ADMIN]);
        $this->impersonate([Episciences_Acl::ROLE_EDITOR], self::OTHER_UID);
        $this->givenEditor(self::UID, false);
        $this->givenEditor(self::OTHER_UID, true, [], [10, 11]);

        $scope = $this->scope(self::withConflictCheck());

        self::assertSame([10, 11], $scope->docIds);
        self::assertTrue($scope->strict);
    }

    public function testAdministratorSwitchedToAnotherAdministratorReadsTheWholeHistory(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_ADMIN]);
        $this->impersonate([Episciences_Acl::ROLE_ADMIN], self::OTHER_UID);
        $this->givenEditor(self::UID, false);
        $this->givenEditor(self::OTHER_UID, false);

        $scope = $this->scope(self::withConflictCheck(), [11]);

        self::assertSame(self::JOURNAL_DOCIDS, $scope->docIds);
        self::assertFalse($scope->strict);
    }

    public function testHistoryOptionsKeepTheListOptions(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_EDITOR]);
        $this->givenEditor(self::UID, true, [], [10]);

        $options = $this->scope(self::withConflictCheck())->historyOptions(['limit' => '10', 'strict' => false]);

        self::assertSame(['limit' => '10', 'strict' => true], $options);
    }

    public function testDefaultSourcesAreUsedWhenNoneIsGiven(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $this->db->respondTo('/^SELECT `PAPERS`\.`DOCID` FROM `PAPERS` WHERE \(RVID = ' . RVID . '\)/', [['DOCID' => '7'], ['DOCID' => '9']]);

        $scope = HistoryScope::forLoggedUser($this->journal([]));

        self::assertSame([7, 9], $scope->docIds);
    }

    public function testConflictAnswersAreReadInOneQuery(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_EDITOR]);
        $this->db->respondTo('/FROM `paper_conflicts`/i', [['DOCID' => '10'], ['DOCID' => '11'], ['DOCID' => '20']]);

        $scope = HistoryScope::forLoggedUser($this->journal(self::withConflictCheck()));

        self::assertSame([10, 11, 20], $scope->docIds);
        self::assertCount(1, $this->db->selects());
        // The answer is about the permanent paper id, whatever the versions left
        self::assertStringContainsString('p.PAPERID = c.paper_id', $this->db->selects()[0]);
        self::assertStringContainsString('(c.`by` = ' . self::UID . ") AND (c.answer = 'no') AND (p.RVID = " . RVID . ')', $this->db->selects()[0]);
    }

    /**
     * The conflicts declared in other journals are left out by the query: they used to stop the page
     */
    public function testAdministratorConflictsAreThoseOfTheJournal(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_ADMIN]);
        $this->db->respondTo('/FROM `paper_conflicts`/i', [['DOCID' => '9']]);
        $this->db->respondTo('/^SELECT `PAPERS`\.`DOCID` FROM `PAPERS`/', [['DOCID' => '7'], ['DOCID' => '9']]);

        $scope = HistoryScope::forLoggedUser($this->journal(self::withConflictCheck()));

        self::assertSame([7], $scope->docIds);
        self::assertTrue($scope->strict);
        $conflicts = array_values(array_filter($this->db->selects(), static fn(string $sql): bool => str_contains($sql, 'paper_conflicts')));
        self::assertStringContainsString("(c.answer = 'yes') AND (p.RVID = " . RVID . ')', $conflicts[0]);
    }
}
