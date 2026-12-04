<?php

declare(strict_types=1);

namespace unit\library\Episciences\Paper;

use Episciences\Paper\ReassignmentPolicy;
use Episciences\Paper\ReassignmentRefusal;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ReassignmentPolicyTest extends TestCase
{
    /**
     * @return iterable<string, array{bool, bool, int, bool, bool, int, ?ReassignmentRefusal}>
     */
    public static function openReassignmentCases(): iterable
    {
        yield 'assigned editor on special issue with setting enabled' => [
            true, true, 10, false, true, 99, null,
        ];
        yield 'secretary on special issue with setting enabled' => [
            true, true, 10, true, false, 99, null,
        ];
        yield 'volume is not a special issue' => [
            false, true, 10, false, true, 99, ReassignmentRefusal::NOT_ALLOWED_BY_SETTINGS,
        ];
        yield 'journal setting disables reassignment' => [
            true, false, 10, false, true, 99, ReassignmentRefusal::NOT_ALLOWED_BY_SETTINGS,
        ];
        yield 'unassigned guest editor is refused' => [
            true, true, 10, false, false, 99, ReassignmentRefusal::NOT_AUTHORIZED_ON_PAPER,
        ];
        yield 'paper contributor cannot reassign own paper' => [
            true, true, 99, true, true, 99, ReassignmentRefusal::NOT_AUTHORIZED_ON_PAPER,
        ];
        yield 'anonymous user is refused' => [
            true, true, 0, false, false, 99, ReassignmentRefusal::NOT_AUTHORIZED_ON_PAPER,
        ];
    }

    #[DataProvider('openReassignmentCases')]
    public function testCanOpenReassignment(
        bool $isSpecialIssue,
        bool $editorsCanReassign,
        int $actingUid,
        bool $isSecretary,
        bool $isPaperEditor,
        int $paperOwnerUid,
        ?ReassignmentRefusal $expected
    ): void {
        self::assertSame(
            $expected,
            ReassignmentPolicy::canOpenReassignment(
                $isSpecialIssue,
                $editorsCanReassign,
                $actingUid,
                $isSecretary,
                $isPaperEditor,
                $paperOwnerUid
            )
        );
    }

    public function testFilterEligibleEditorUidsExcludesActingUserAndAssignedEditors(): void
    {
        $eligible = ReassignmentPolicy::filterEligibleEditorUids(
            [10, 20, 30, 40, 30, 0],
            [10, 20],
            10
        );

        self::assertSame([30, 40], $eligible);
    }

    /**
     * @return iterable<string, array{int, list<int>, list<int>, ?ReassignmentRefusal}>
     */
    public static function targetEditorCases(): iterable
    {
        yield 'eligible volume editor is accepted' => [30, [10, 20, 30], [10, 20], null];
        yield 'cannot reassign to self' => [10, [10, 20, 30], [10], ReassignmentRefusal::INVALID_TARGET_EDITOR];
        yield 'cannot reassign to editor already assigned to paper' => [20, [10, 20, 30], [10, 20], ReassignmentRefusal::INVALID_TARGET_EDITOR];
        yield 'cannot reassign to editor outside the volume' => [99, [10, 20, 30], [10], ReassignmentRefusal::INVALID_TARGET_EDITOR];
        yield 'zero target uid is rejected' => [0, [10, 20, 30], [10], ReassignmentRefusal::INVALID_TARGET_EDITOR];
    }

    /**
     * @param list<int> $volumeEditorUids
     * @param list<int> $paperEditorUids
     */
    #[DataProvider('targetEditorCases')]
    public function testCheckReassignmentValidatesTargetEditor(
        int $targetEditorUid,
        array $volumeEditorUids,
        array $paperEditorUids,
        ?ReassignmentRefusal $expected
    ): void {
        self::assertSame(
            $expected,
            ReassignmentPolicy::checkReassignment(
                true,
                true,
                10,
                false,
                true,
                99,
                $targetEditorUid,
                $volumeEditorUids,
                $paperEditorUids
            )
        );
    }
}
