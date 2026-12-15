<?php

declare(strict_types=1);

namespace unit\library\Episciences\Paper\Review;

use Episciences\Paper\Review\RatingAccessContext;
use Episciences\Paper\Review\RatingAccessPolicy;
use Episciences\Paper\Review\RatingAccessRefusal;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RatingAccessPolicyTest extends TestCase
{
    private const int LOGGED_UID = 10;
    private const int OTHER_REVIEWER_UID = 20;

    /**
     * @param array<string, bool> $flags context flags differing from a user with no relation to the paper
     */
    private static function context(?int $requestedReviewerUid, array $flags = []): RatingAccessContext
    {
        return new RatingAccessContext(
            loggedUid: self::LOGGED_UID,
            requestedReviewerUid: $requestedReviewerUid,
            isAssignedReviewer: $flags['isAssignedReviewer'] ?? false,
            isAuthorOrCoAuthor: $flags['isAuthorOrCoAuthor'] ?? false,
            isEditorialMember: $flags['isEditorialMember'] ?? false,
            hasEditorialPermission: $flags['hasEditorialPermission'] ?? false,
            hasConflictOfInterest: $flags['hasConflictOfInterest'] ?? false,
            hasPendingInvitation: $flags['hasPendingInvitation'] ?? false,
            isTargetAssignedReviewer: $flags['isTargetAssignedReviewer'] ?? false,
            isTargetAuthorOrCoAuthor: $flags['isTargetAuthorOrCoAuthor'] ?? false,
        );
    }

    /**
     * @return array<string, bool>
     */
    private static function editorialMember(): array
    {
        return ['isEditorialMember' => true, 'hasEditorialPermission' => true];
    }

    /**
     * @return iterable<string, array{RatingAccessContext, ?RatingAccessRefusal}>
     */
    public static function withoutReviewerGiven(): iterable
    {
        yield 'assigned reviewer' => [self::context(null, ['isAssignedReviewer' => true]), null];
        yield 'not a reviewer' => [self::context(null), RatingAccessRefusal::ASSIGNED_REVIEWER_REQUIRED];
        yield 'editorial member who is not a reviewer' => [
            self::context(null, self::editorialMember()),
            RatingAccessRefusal::ASSIGNED_REVIEWER_REQUIRED,
        ];
        yield 'assigned reviewer who is a co-author' => [
            self::context(null, ['isAssignedReviewer' => true, 'isAuthorOrCoAuthor' => true]),
            RatingAccessRefusal::AUTHOR_OR_CO_AUTHOR,
        ];
        yield 'assigned reviewer with a pending invitation for a later version' => [
            self::context(null, ['isAssignedReviewer' => true, 'hasPendingInvitation' => true]),
            null,
        ];
    }

    #[DataProvider('withoutReviewerGiven')]
    public function testReviewerRatesTheirAssignedPaper(RatingAccessContext $context, ?RatingAccessRefusal $expected): void
    {
        self::assertSame($expected, RatingAccessPolicy::check($context));
    }

    /**
     * @return iterable<string, array{RatingAccessContext, ?RatingAccessRefusal}>
     */
    public static function withOwnUidGiven(): iterable
    {
        yield 'editorial member' => [self::context(self::LOGGED_UID, self::editorialMember()), null];
        yield 'editorial member already reviewer' => [
            self::context(self::LOGGED_UID, self::editorialMember() + ['isAssignedReviewer' => true]),
            null,
        ];
        yield 'reviewer without editorial role' => [
            self::context(self::LOGGED_UID, ['isAssignedReviewer' => true]),
            RatingAccessRefusal::EDITORIAL_ROLE_REQUIRED,
        ];
        yield 'editor kept out by the journal rules' => [
            self::context(self::LOGGED_UID, ['isEditorialMember' => true]),
            RatingAccessRefusal::PAPER_PERMISSIONS,
        ];
        yield 'editorial member with a conflict of interest' => [
            self::context(self::LOGGED_UID, self::editorialMember() + ['hasConflictOfInterest' => true]),
            RatingAccessRefusal::CONFLICT_OF_INTEREST,
        ];
        yield 'editorial member with a pending invitation' => [
            self::context(self::LOGGED_UID, self::editorialMember() + ['hasPendingInvitation' => true]),
            RatingAccessRefusal::PENDING_INVITATION,
        ];
        yield 'editorial member who is an author' => [
            self::context(self::LOGGED_UID, self::editorialMember() + ['isAuthorOrCoAuthor' => true]),
            RatingAccessRefusal::AUTHOR_OR_CO_AUTHOR,
        ];
    }

    #[DataProvider('withOwnUidGiven')]
    public function testEditorialMemberRatesThePaperThemselves(RatingAccessContext $context, ?RatingAccessRefusal $expected): void
    {
        self::assertSame($expected, RatingAccessPolicy::check($context));
    }

    /**
     * @return iterable<string, array{RatingAccessContext, ?RatingAccessRefusal}>
     */
    public static function withAnotherReviewerGiven(): iterable
    {
        yield 'editorial member for an assigned reviewer' => [
            self::context(self::OTHER_REVIEWER_UID, self::editorialMember() + ['isTargetAssignedReviewer' => true]),
            null,
        ];
        yield 'editorial member for a user who is not a reviewer' => [
            self::context(self::OTHER_REVIEWER_UID, self::editorialMember()),
            RatingAccessRefusal::TARGET_NOT_ASSIGNED_REVIEWER,
        ];
        yield 'editorial member for a reviewer who is a co-author' => [
            self::context(self::OTHER_REVIEWER_UID, self::editorialMember() + [
                'isTargetAssignedReviewer' => true,
                'isTargetAuthorOrCoAuthor' => true,
            ]),
            RatingAccessRefusal::TARGET_IS_AUTHOR_OR_CO_AUTHOR,
        ];
        yield 'reviewer of the paper without editorial role' => [
            self::context(self::OTHER_REVIEWER_UID, ['isAssignedReviewer' => true, 'isTargetAssignedReviewer' => true]),
            RatingAccessRefusal::EDITORIAL_ROLE_REQUIRED,
        ];
        yield 'editor kept out by the journal rules' => [
            self::context(self::OTHER_REVIEWER_UID, ['isEditorialMember' => true, 'isTargetAssignedReviewer' => true]),
            RatingAccessRefusal::PAPER_PERMISSIONS,
        ];
        yield 'editorial member with a conflict of interest' => [
            self::context(self::OTHER_REVIEWER_UID, self::editorialMember() + [
                'hasConflictOfInterest' => true,
                'isTargetAssignedReviewer' => true,
            ]),
            RatingAccessRefusal::CONFLICT_OF_INTEREST,
        ];
        yield 'editorial member who is a co-author' => [
            self::context(self::OTHER_REVIEWER_UID, self::editorialMember() + [
                'isAuthorOrCoAuthor' => true,
                'isTargetAssignedReviewer' => true,
            ]),
            RatingAccessRefusal::AUTHOR_OR_CO_AUTHOR,
        ];
        yield 'editorial member with a pending invitation, for an assigned reviewer' => [
            self::context(self::OTHER_REVIEWER_UID, self::editorialMember() + [
                'hasPendingInvitation' => true,
                'isTargetAssignedReviewer' => true,
            ]),
            null,
        ];
    }

    #[DataProvider('withAnotherReviewerGiven')]
    public function testEditorialMemberWritesTheRatingOfAnAssignedReviewer(RatingAccessContext $context, ?RatingAccessRefusal $expected): void
    {
        self::assertSame($expected, RatingAccessPolicy::check($context));
    }

    public function testOwnRatingIsWhenTheGivenReviewerIsTheLoggedUser(): void
    {
        self::assertTrue(self::context(self::LOGGED_UID)->isForOwnRating());
        self::assertFalse(self::context(self::OTHER_REVIEWER_UID)->isForOwnRating());
        self::assertFalse(self::context(null)->isForOwnRating());
    }

    public function testRefusalValuesNameTheRules(): void
    {
        $values = array_map(static fn(RatingAccessRefusal $refusal): string => $refusal->value, RatingAccessRefusal::cases());

        self::assertSame(array_values(array_unique($values)), $values);
        foreach ($values as $value) {
            self::assertMatchesRegularExpression('/^[a-z_]+$/', $value);
        }
    }
}
