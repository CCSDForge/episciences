<?php

declare(strict_types=1);

namespace unit\library\Episciences\Paper;

use Episciences\Paper\NewVersionContext;
use Episciences\Paper\NewVersionPolicy;
use Episciences\Paper\PaperEditAccessPolicy;
use Episciences\Paper\PaperEditContext;
use Episciences\Paper\RevisionAnswerContext;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class NewVersionPolicyTest extends TestCase
{
    /**
     * @return iterable<string, array{RevisionAnswerContext, bool}>
     */
    public static function revisionAnswerCases(): iterable
    {
        yield 'owner' => [self::answer(isOwner: true), true];
        yield 'owner in conflict' => [self::answer(isOwner: true, hasConflict: true), true];
        yield 'secretary' => [self::answer(isSecretary: true), true];
        yield 'secretary in conflict' => [self::answer(isSecretary: true, hasConflict: true), false];
        yield 'other user' => [self::answer(), false];
        yield 'not logged in' => [self::answer(isLogged: false, isOwner: true, isSecretary: true), false];
    }

    #[DataProvider('revisionAnswerCases')]
    public function testRevisionRequestIsAnsweredByTheOwnerAndTheSecretariesWithoutConflict(
        RevisionAnswerContext $context,
        bool $expected
    ): void {
        self::assertSame($expected, NewVersionPolicy::mayAnswerRevisionRequest($context));
    }

    /**
     * @return iterable<string, array{NewVersionContext, bool}>
     */
    public static function finalVersionCases(): iterable
    {
        yield 'owner' => [self::newVersion(isOwner: true), true];
        yield 'co-author' => [self::newVersion(isCoAuthor: true), true];
        yield 'editorial staff' => [self::newVersion(isEditorialStaffOfPaper: true), true];
        yield 'editorial staff in conflict' => [self::newVersion(isEditorialStaffOfPaper: true, hasConflict: true), false];
        yield 'owner of a deleted paper' => [self::newVersion(isDeletedOrRemoved: true, isOwner: true), false];
        yield 'other user' => [self::newVersion(), false];
    }

    #[DataProvider('finalVersionCases')]
    public function testFinalVersionIsRecordedByTheContributorsAndTheEditorialStaffWithoutConflict(
        NewVersionContext $context,
        bool $expected
    ): void {
        self::assertSame($expected, NewVersionPolicy::mayRecordFinalVersion($context));
    }

    /**
     * @return iterable<string, array{NewVersionContext, bool}>
     */
    public static function newVersionCases(): iterable
    {
        yield 'owner' => [self::newVersion(isOwner: true), true];
        yield 'owner of a deleted paper' => [self::newVersion(isDeletedOrRemoved: true, isOwner: true), true];
        yield 'secretary' => [self::newVersion(isSecretary: true, isEditorialStaffOfPaper: true), true];
        yield 'secretary in conflict' => [
            self::newVersion(isSecretary: true, isEditorialStaffOfPaper: true, hasConflict: true),
            false,
        ];
        yield 'co-author' => [self::newVersion(isCoAuthor: true), true];
        yield 'assigned editor' => [self::newVersion(isEditorialStaffOfPaper: true), true];
        yield 'assigned editor of a deleted paper' => [
            self::newVersion(isDeletedOrRemoved: true, isEditorialStaffOfPaper: true),
            false,
        ];
        yield 'other user' => [self::newVersion(), false];
        yield 'not logged in' => [self::newVersion(isLogged: false), false];
    }

    #[DataProvider('newVersionCases')]
    public function testNewVersionIsLinkedByWhoeverAnswersTheRevisionOrRecordsTheFinalVersion(
        NewVersionContext $context,
        bool $expected
    ): void {
        self::assertSame($expected, NewVersionPolicy::mayLinkNewVersion($context));
    }

    /**
     * The final version keeps the rule of the contributor pages, for every combination of inputs.
     */
    public function testFinalVersionFollowsTheContributorRule(): void
    {
        for ($bits = 0; $bits < 32; $bits++) {
            [$deleted, $owner, $coAuthor, $staff, $conflict] = array_map(
                static fn(int $bit): bool => ($bits & (1 << $bit)) !== 0,
                range(0, 4)
            );
            $editContext = new PaperEditContext(
                isDeletedOrRemoved: $deleted,
                isPublished: false,
                isAbandoned: false,
                isAbandonableStatus: false,
                isOwner: $owner,
                isCoAuthor: $coAuthor,
                isSecretary: false,
                isEditorialStaffOfPaper: $staff,
                isAssignedEditor: false,
                hasConflict: $conflict,
                canOwnerAbandon: false,
                canEditorAbandon: false,
            );
            $context = self::newVersion(
                isDeletedOrRemoved: $deleted,
                isOwner: $owner,
                isCoAuthor: $coAuthor,
                isEditorialStaffOfPaper: $staff,
                hasConflict: $conflict
            );

            self::assertSame(
                PaperEditAccessPolicy::checkContributorOrEditorialAccess($editContext) === null,
                NewVersionPolicy::mayRecordFinalVersion($context),
                'inputs ' . $bits
            );
        }
    }

    private static function answer(
        bool $isLogged = true,
        bool $isOwner = false,
        bool $isSecretary = false,
        bool $hasConflict = false,
    ): RevisionAnswerContext {
        return new RevisionAnswerContext($isLogged, $isOwner, $isSecretary, $hasConflict);
    }

    private static function newVersion(
        bool $isLogged = true,
        bool $isDeletedOrRemoved = false,
        bool $isOwner = false,
        bool $isCoAuthor = false,
        bool $isSecretary = false,
        bool $isEditorialStaffOfPaper = false,
        bool $hasConflict = false,
    ): NewVersionContext {
        return new NewVersionContext(
            answer: new RevisionAnswerContext($isLogged, $isOwner, $isSecretary, $hasConflict),
            isDeletedOrRemoved: $isDeletedOrRemoved,
            isCoAuthor: $isCoAuthor,
            isEditorialStaffOfPaper: $isEditorialStaffOfPaper,
        );
    }
}
