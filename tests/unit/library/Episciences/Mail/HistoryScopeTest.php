<?php

declare(strict_types=1);

namespace unit\library\Episciences\Mail;

use Episciences\Mail\HistoryScope;
use Episciences_Acl;
use Episciences_Editor;
use Episciences_Paper;
use Episciences_Review;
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
     * @param list<list<int>> $versionsNotInConflict versions of each paper without declared conflict
     */
    private function givenEditor(int $uid, bool $mayDeclareConflict, array $assignedDocIds = [], array $versionsNotInConflict = []): void
    {
        $papers = [];
        foreach ($versionsNotInConflict as $versions) {
            $paper = $this->createMock(Episciences_Paper::class);
            $paper->method('getVersionsIds')->willReturn($versions);
            $papers[] = $paper;
        }

        $editor = $this->createMock(Episciences_Editor::class);
        $editor->method('isNotAllowedToDeclareConflict')->willReturn(!$mayDeclareConflict);
        $editor->method('getAssignedPapers')->willReturn(array_fill_keys($assignedDocIds, new stdClass()));
        $editor->method('getPapersNotInConflict')->willReturn($papers);
        $this->editors[$uid] = $editor;
    }

    /**
     * @param array<string, mixed> $settings
     * @param list<int> $docIdsInConflict
     */
    private function scope(array $settings, array $docIdsInConflict = []): HistoryScope
    {
        $editors = $this->editors;

        return HistoryScope::forLoggedUser(
            $this->journal($settings),
            static fn(int $uid): Episciences_Editor => $editors[$uid],
            static fn(Episciences_Review $journal): array => self::JOURNAL_DOCIDS,
            static fn(int $uid): array => $docIdsInConflict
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

        set_error_handler(static fn(): bool => true, E_USER_NOTICE);
        try {
            $scope = $this->scope([Episciences_Review::SETTING_ENCAPSULATE_EDITORS => '1']);
        } finally {
            restore_error_handler();
        }

        self::assertSame([], $scope->docIds);
    }

    public function testEditorReadsTheMailsOfThePapersWithoutDeclaredConflict(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_EDITOR]);
        $this->givenEditor(self::UID, true, [], [[10, 11], [13]]);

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
        $this->givenEditor(self::UID, true, [], [[12]]);
        $this->givenEditor(self::OTHER_UID, true, [], [[10], [11]]);

        $scope = $this->scope(self::withConflictCheck());

        self::assertSame([12], $scope->docIds);
        self::assertTrue($scope->strict);
    }

    public function testAdministratorSwitchedToAnEditorReadsThePapersWithoutConflictOfTheEditor(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_ADMIN]);
        $this->impersonate([Episciences_Acl::ROLE_EDITOR], self::OTHER_UID);
        $this->givenEditor(self::UID, false);
        $this->givenEditor(self::OTHER_UID, true, [], [[10, 11]]);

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
        $this->givenEditor(self::UID, true, [], [[10]]);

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
}
