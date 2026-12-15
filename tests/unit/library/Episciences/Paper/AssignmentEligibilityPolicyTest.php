<?php

declare(strict_types=1);

namespace unit\library\Episciences\Paper;

use Episciences\Paper\AssignmentCandidate;
use Episciences\Paper\AssignmentEligibilityPolicy;
use Episciences\Paper\AssignmentIneligibility;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AssignmentEligibilityPolicyTest extends TestCase
{
    /**
     * Every combination of the candidate facts and of the conflict of interest option
     *
     * @return iterable<string, array{bool, bool, bool, bool, bool, bool}>
     */
    public static function everyCandidate(): iterable
    {
        for ($bits = 0; $bits < 64; $bits++) {
            $facts = [];
            for ($bit = 0; $bit < 6; $bit++) {
                $facts[] = (bool)($bits & (1 << $bit));
            }
            yield sprintf(
                'role=%d contributor=%d coauthor=%d conflict=%d declined=%d coi=%d',
                ...array_map('intval', $facts)
            ) => [$facts[0], $facts[1], $facts[2], $facts[3], $facts[4], $facts[5]];
        }
    }

    #[DataProvider('everyCandidate')]
    public function testOnlyARoleHolderWithoutTieToThePaperMayBeAssigned(
        bool $hasRequiredRole,
        bool $isContributor,
        bool $isCoAuthor,
        bool $hasDeclaredConflict,
        bool $hasDeclinedPaper,
        bool $conflictsOfInterestEnabled
    ): void {
        $candidate = new AssignmentCandidate($hasRequiredRole, $isContributor, $isCoAuthor, $hasDeclaredConflict, $hasDeclinedPaper);

        $expected = match (true) {
            !$hasRequiredRole => AssignmentIneligibility::ROLE_REQUIRED,
            $isContributor => AssignmentIneligibility::CONTRIBUTOR,
            $isCoAuthor => AssignmentIneligibility::CO_AUTHOR,
            $conflictsOfInterestEnabled && $hasDeclaredConflict => AssignmentIneligibility::CONFLICT_DECLARED,
            $hasDeclinedPaper => AssignmentIneligibility::PAPER_DECLINED,
            default => null,
        };

        self::assertSame($expected, AssignmentEligibilityPolicy::check($candidate, $conflictsOfInterestEnabled));
    }

    public function testRoleHolderWithoutTieToThePaperMayBeAssigned(): void
    {
        self::assertNull(AssignmentEligibilityPolicy::check(new AssignmentCandidate(true, false, false, false, false), true));
    }

    public function testDeclaredConflictIsIgnoredWhenTheJournalDoesNotHandleConflicts(): void
    {
        $candidate = new AssignmentCandidate(true, false, false, true, false);

        self::assertNull(AssignmentEligibilityPolicy::check($candidate, false));
        self::assertSame(AssignmentIneligibility::CONFLICT_DECLARED, AssignmentEligibilityPolicy::check($candidate, true));
    }

    /**
     * @return iterable<string, array{AssignmentCandidate, AssignmentIneligibility}>
     */
    public static function singleTies(): iterable
    {
        yield 'no offered role' => [new AssignmentCandidate(false, false, false, false, false), AssignmentIneligibility::ROLE_REQUIRED];
        yield 'contributor' => [new AssignmentCandidate(true, true, false, false, false), AssignmentIneligibility::CONTRIBUTOR];
        yield 'co-author' => [new AssignmentCandidate(true, false, true, false, false), AssignmentIneligibility::CO_AUTHOR];
        yield 'declared conflict' => [new AssignmentCandidate(true, false, false, true, false), AssignmentIneligibility::CONFLICT_DECLARED];
        yield 'declined the paper' => [new AssignmentCandidate(true, false, false, false, true), AssignmentIneligibility::PAPER_DECLINED];
    }

    #[DataProvider('singleTies')]
    public function testEachTieToThePaperPreventsTheAssignment(AssignmentCandidate $candidate, AssignmentIneligibility $expected): void
    {
        self::assertSame($expected, AssignmentEligibilityPolicy::check($candidate, true));
    }
}
