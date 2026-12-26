<?php

declare(strict_types=1);

namespace unit\library\Episciences\Paper;

use Episciences\Paper\VolumePositionsViewer;
use Episciences\Paper\VolumePositionsVisibilityPolicy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class VolumePositionsVisibilityPolicyTest extends TestCase
{
    /**
     * @return iterable<string, array{VolumePositionsViewer, bool}>
     */
    public static function viewerTruthTable(): iterable
    {
        yield 'secretary sees all even when editors and copy editors are encapsulated' => [
            new VolumePositionsViewer(true, true, true, true, true),
            true,
        ];
        yield 'unencapsulated editor sees all' => [
            new VolumePositionsViewer(false, true, false, false, true),
            true,
        ];
        yield 'encapsulated editor is restricted' => [
            new VolumePositionsViewer(false, true, false, true, false),
            false,
        ];
        yield 'encapsulated editor who is also copy editor follows editor encapsulation' => [
            new VolumePositionsViewer(false, true, true, true, false),
            false,
        ];
        yield 'unencapsulated copy editor sees all' => [
            new VolumePositionsViewer(false, false, true, true, false),
            true,
        ];
        yield 'encapsulated copy editor is restricted' => [
            new VolumePositionsViewer(false, false, true, false, true),
            false,
        ];
        yield 'guest editor alone is restricted' => [
            new VolumePositionsViewer(false, false, false, false, false),
            false,
        ];
    }

    #[DataProvider('viewerTruthTable')]
    public function testSeesEveryJournalPaperFollowsEditorialEncapsulationRules(
        VolumePositionsViewer $viewer,
        bool $expected
    ): void {
        self::assertSame($expected, VolumePositionsVisibilityPolicy::seesEveryJournalPaper($viewer));
    }

    public function testSecretarySeesAllPapersExceptOwnAndConflicted(): void
    {
        $viewer = new VolumePositionsViewer(true, false, false, true, true);
        $visible = VolumePositionsVisibilityPolicy::filterVisiblePaperIds(
            $viewer,
            [10, 20, 30, 40],
            [20],
            [20, 30],
            [40],
            20
        );

        // Current paper (20) is always kept; other own (30) and conflicted (40) are excluded; unassigned (10) is kept
        self::assertSame([10, 20], $visible);
    }

    public function testUnencapsulatedEditorSeesAllNonOwnNonConflictedPapers(): void
    {
        $viewer = new VolumePositionsViewer(false, true, false, false, true);
        $visible = VolumePositionsVisibilityPolicy::filterVisiblePaperIds(
            $viewer,
            [10, 20, 30, 40],
            [20],
            [30],
            [40],
            10
        );

        self::assertSame([10, 20], $visible);
    }

    /**
     * @return iterable<string, array{VolumePositionsViewer}>
     */
    public static function restrictedViewers(): iterable
    {
        yield 'encapsulated editor' => [new VolumePositionsViewer(false, true, false, true, false)];
        yield 'encapsulated copy editor' => [new VolumePositionsViewer(false, false, true, false, true)];
        yield 'guest editor alone' => [new VolumePositionsViewer(false, false, false, false, false)];
    }

    #[DataProvider('restrictedViewers')]
    public function testRestrictedViewerSeesOnlyCurrentAndAssignedPapersWithoutOwnOrConflict(
        VolumePositionsViewer $viewer
    ): void {
        $visible = VolumePositionsVisibilityPolicy::filterVisiblePaperIds(
            $viewer,
            [10, 20, 30, 40, 50],
            [20, 30, 40],
            [30],
            [40],
            10
        );

        // 10 is current; 20 is assigned without own/conflict; 30 is own; 40 is conflicted; 50 is unassigned
        self::assertSame([10, 20], $visible);
    }

    public function testUnencapsulatedCopyEditorSeesAllNonOwnNonConflictedPapers(): void
    {
        $viewer = new VolumePositionsViewer(false, false, true, true, false);
        $visible = VolumePositionsVisibilityPolicy::filterVisiblePaperIds(
            $viewer,
            [10, 20, 30, 40],
            [20],
            [30],
            [40],
            10
        );

        self::assertSame([10, 20], $visible);
    }

    public function testCurrentPaperIsAlwaysKeptAndEmptyCandidatesReturnEmptyList(): void
    {
        $viewer = new VolumePositionsViewer(false, true, false, true, true);

        self::assertSame(
            [10],
            VolumePositionsVisibilityPolicy::filterVisiblePaperIds($viewer, [10, 40], [], [10], [10, 40], 10)
        );
        self::assertSame(
            [],
            VolumePositionsVisibilityPolicy::filterVisiblePaperIds($viewer, [], [10], [], [], 10)
        );
    }
}
